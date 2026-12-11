@extends('trainee.layouts.app', ['title' => 'Tuition & Payments | MCARE Trainee'])

@section('content')
@php
    $soaPreviewUrl = route('trainee.payments.soa.preview', ['enrollment_id' => $application->id]);
    $soaDownloadUrl = route('trainee.payments.soa', ['enrollment_id' => $application->id]);
    $soaRevisionUrl = route('trainee.payments.soa.revision', ['enrollment_id' => $application->id]);
    $canSubmitPayment = $canSubmitPayment ?? (
        ! $application->is_historical_record
        && in_array($application->learning_status, [null, \App\Models\EnrollmentApplication::LEARNING_ACTIVE], true)
    );
    $approvedEnrollments = $approvedEnrollments ?? collect([$application]);
    $soaRevision = $soaRevision ?? '';
    $soaShowTraineeId = $soaShowTraineeId ?? false;
    $programLabel = $application->trainingProgram?->name
        ?? $application->batch?->program?->name
        ?? ($application->program ?: 'Caregiving NC II');
@endphp
<section class="space-y-6" data-trainee-payments data-soa-revision-url="{{ $soaRevisionUrl }}" data-soa-revision="{{ $soaRevision }}">
    <header class="flex flex-col gap-4 border-b border-slate-200 pb-5 sm:pb-6 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <p class="dashboard-section-kicker">Tuition &amp; Financial Records</p>
            <h1 class="dashboard-section-title mt-2 text-2xl sm:text-3xl">Payment summary</h1>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
                @if ($canSubmitPayment)
                    View your program tuition breakdown, transaction history with Official Receipt &amp; Physical Invoice numbers, live Statement of Account (SOA), or make a payment.
                @else
                    Read-only financial ledger and official Statement of Account (SOA) for your completed enrollment record (<span class="font-mono font-semibold">{{ $application->enrollment_number }}</span>).
                @endif
            </p>
        </div>

        @if ($approvedEnrollments->count() > 1)
            <div class="w-full max-w-xs shrink-0">
                <label for="trainee-soa-enrollment-switch" class="mb-1 block text-xs font-bold uppercase text-slate-500">Enrollment Record</label>
                <select id="trainee-soa-enrollment-switch" class="form-field text-xs font-semibold" onchange="if(this.value) window.location.href=this.value;">
                    @foreach ($approvedEnrollments as $enr)
                        @php
                            $enrProgram = $enr->trainingProgram?->name ?? $enr->batch?->program?->name ?? ($enr->program ?: 'Program');
                            $enrStatus = $enr->learning_status === \App\Models\EnrollmentApplication::LEARNING_GRADUATED ? 'Graduated' : 'Active';
                        @endphp
                        <option value="{{ route('trainee.payments', ['enrollment_id' => $enr->id]) }}" @selected($enr->id === $application->id)>
                            {{ $enr->enrollment_number }} · {{ $enrProgram }} ({{ $enrStatus }})
                        </option>
                    @endforeach
                </select>
            </div>
        @endif
    </header>

    @if (session('payment_notice'))
        <div class="rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm font-semibold text-sky-800">
            {{ session('payment_notice') }}
        </div>
    @endif

    @if ($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm font-semibold text-rose-800">
            <ul class="list-disc pl-5 space-y-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <!-- Milestone Financial Status -->
    @if ($application->remainingBalance() <= 0)
        <div class="rounded-2xl border border-emerald-200 bg-gradient-to-r from-emerald-50 to-teal-50 p-4 sm:p-5 text-emerald-950">
            <div class="flex items-start gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-600 text-white">
                    <x-dashboard-icon name="check" class="h-6 w-6" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-base font-bold">Program Tuition Fully Settled</h2>
                    <p class="text-xs text-emerald-800">All financial requirements for {{ $programLabel }} are settled. You can preview or download your Statement of Account anytime.</p>
                </div>
            </div>
        </div>
    @elseif ($application->isDownpaymentSatisfied())
        <div class="rounded-2xl border border-sky-200 bg-gradient-to-r from-sky-50 to-indigo-50 p-4 sm:p-5 text-sky-950">
            <div class="flex items-start gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-sky-600 text-white">
                    <x-dashboard-icon name="circle-check" class="h-6 w-6" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-base font-bold">Downpayment Milestone Confirmed — In Good Standing</h2>
                    <p class="text-xs text-sky-800">Your initial downpayment was verified. You have full access to training modules and LMS activities.</p>
                </div>
            </div>
        </div>
    @elseif ($canSubmitPayment)
        <div class="rounded-2xl border border-amber-200 bg-gradient-to-r from-amber-50 to-orange-50 p-4 sm:p-5 text-amber-950">
            <div class="flex items-start gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-600 text-white">
                    <x-dashboard-icon name="triangle-exclamation" class="h-6 w-6" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-base font-bold">Initial Downpayment (₱{{ number_format((float) ($application->downpayment_amount ?? 2000.00), 2) }}) Required</h2>
                    <p class="text-xs text-amber-800">Please pay at the cashier or online to activate your classroom and training schedule.</p>
                </div>
            </div>
        </div>
    @endif

    <!-- 4 Metric Cards -->
    <div class="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4" data-trainee-stat-cards>
        <article class="dashboard-stat min-h-0" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="dashboard-stat-label">Total Program Tuition</p>
                <p class="dashboard-stat-value">₱{{ number_format((float) ($application->total_program_fee ?? 22000.00), 2) }}</p>
                @if ((float) ($application->owwa_deduction ?? 0) > 0)
                    <p class="mt-1 text-[11px] font-semibold text-emerald-700">Less OWWA: ₱{{ number_format((float) $application->owwa_deduction, 2) }} (Net: ₱{{ number_format($application->netAmountDue(), 2) }})</p>
                @endif
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200" data-trainee-stat-icon><x-dashboard-icon name="file-text" class="h-5 w-5" /></span>
        </article>
        <article class="dashboard-stat min-h-0" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="dashboard-stat-label">Downpayment Requirement</p>
                <p class="dashboard-stat-value text-purple-700">₱{{ number_format((float) ($application->downpayment_amount ?? 2000.00), 2) }}</p>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-purple-50 text-purple-700 ring-1 ring-purple-100" data-trainee-stat-icon><x-dashboard-icon name="credit-card" class="h-5 w-5" /></span>
        </article>
        <article class="dashboard-stat min-h-0" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="dashboard-stat-label">Total Paid to Date</p>
                <p class="dashboard-stat-value text-emerald-700">₱{{ number_format((float) ($application->total_paid_amount ?? 0.00), 2) }}</p>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100" data-trainee-stat-icon><x-dashboard-icon name="circle-check" class="h-5 w-5" /></span>
        </article>
        <article class="dashboard-stat min-h-0" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="dashboard-stat-label">Remaining Balance</p>
                <p class="dashboard-stat-value {{ $application->remainingBalance() <= 0 ? 'text-emerald-700' : 'text-amber-700' }}">
                    ₱{{ number_format($application->remainingBalance(), 2) }}
                </p>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg {{ $application->remainingBalance() <= 0 ? 'bg-emerald-50 text-emerald-700 ring-emerald-100' : 'bg-amber-50 text-amber-700 ring-amber-100' }} ring-1" data-trainee-stat-icon><x-dashboard-icon name="signal" class="h-5 w-5" /></span>
        </article>
    </div>

    <!-- Responsive Grid: On Phone (<md), Transactions appear FIRST and SOA requires click-to-preview; on Tablet/Laptop (md+), Live SOA auto-previews beside Transactions -->
    <div class="grid grid-cols-1 gap-6 md:grid-cols-12 items-start">
        <!-- Primary Column: Transactions FIRST on Phone, alongside Live SOA on Tablet/Laptop -->
        <div class="space-y-6 md:col-span-6 lg:col-span-7">
            <!-- Transaction History Ledger (FIRST so phone users immediately see their transactions) -->
            <section class="dashboard-table-wrap">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-4 py-4 sm:px-5">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-base font-bold text-slate-950">Payment History &amp; Receipt Ledger</h2>
                        <p class="mt-0.5 text-xs text-slate-500">Official log of all recorded tuition payments, Official Receipt (OR #), and Physical Service Invoice numbers.</p>
                    </div>
                    <button type="button" data-open-trainee-soa class="inline-flex min-h-[40px] shrink-0 items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800 hover:bg-emerald-100 transition md:hidden" aria-haspopup="dialog" aria-controls="trainee-soa-modal">
                        <x-dashboard-icon name="file-text" class="h-4 w-4 shrink-0 text-emerald-700" />
                        <span>Preview SOA</span>
                    </button>
                </div>

                <!-- Phone Card List -->
                <div class="space-y-3 p-4 md:hidden">
                    @forelse ($application->paymentTransactions as $tx)
                        <article class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-mono text-xs font-bold break-all text-slate-950">{{ $tx->referenceLabel() }}</p>
                                    @if ($tx->or_number)
                                        <p class="mt-0.5 text-[11px] text-slate-600">OR #: <span class="font-mono font-bold text-slate-900">{{ $tx->or_number }}</span></p>
                                    @endif
                                    @if ($tx->physical_invoice_number)
                                        <p class="mt-0.5 text-[11px] text-emerald-800">Invoice #: <span class="font-mono font-bold">{{ $tx->physical_invoice_number }}</span></p>
                                    @endif
                                    <p class="mt-1 text-xs text-slate-500">{{ $tx->paid_at?->format('M d, Y') ?? $tx->created_at->format('M d, Y') }}</p>
                                </div>
                                <span class="shrink-0 inline-flex rounded px-2 py-0.5 text-xs font-bold {{ $tx->status === 'verified' ? 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200' : ($tx->status === 'pending_verification' ? 'bg-amber-50 text-amber-800 ring-1 ring-amber-200' : 'bg-rose-50 text-rose-800 ring-1 ring-rose-200') }}">
                                    {{ $tx->statusLabel() }}
                                </span>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-3 text-xs">
                                <div>
                                    <dt class="text-slate-500">Classification</dt>
                                    <dd class="mt-0.5 font-semibold text-slate-900">{{ $tx->typeLabel() }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">Channel</dt>
                                    <dd class="mt-0.5 font-semibold text-slate-900">{{ str($tx->payment_channel)->headline() }}</dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="text-slate-500">Amount</dt>
                                    <dd class="mt-0.5 font-bold text-slate-900">₱{{ number_format((float) $tx->amount, 2) }}</dd>
                                </div>
                            </dl>
                            @if ($tx->ticket_number)
                                <p class="mt-2 text-[11px] font-semibold text-amber-700">On-site ticket</p>
                            @endif
                        </article>
                    @empty
                        <div class="py-6 text-center text-slate-500">
                            <p class="font-bold text-slate-900">No payment transactions recorded yet</p>
                            <p class="mt-1 text-xs">{{ $canSubmitPayment ? 'Generate an on-site ticket below or complete an online payment.' : 'Contact the cashier if a payment is missing from this record.' }}</p>
                        </div>
                    @endforelse
                </div>

                <!-- Tablet / Desktop Table -->
                <div class="hidden overflow-x-auto md:block">
                    <table class="dashboard-table w-full min-w-[34rem]">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>OR / Invoice #</th>
                                <th>Classification</th>
                                <th>Channel</th>
                                <th>Amount</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($application->paymentTransactions as $tx)
                                <tr>
                                    <td class="text-xs text-slate-600">{{ $tx->paid_at?->format('M d, Y') ?? $tx->created_at->format('M d, Y') }}</td>
                                    <td>
                                        <p class="font-mono text-xs font-bold text-slate-950">{{ $tx->referenceLabel() }}</p>
                                        @if ($tx->or_number)
                                            <p class="mt-0.5 text-[11px] text-slate-500">OR #: <span class="font-mono font-semibold text-slate-800">{{ $tx->or_number }}</span></p>
                                        @endif
                                        @if ($tx->physical_invoice_number)
                                            <p class="mt-0.5 text-[11px] text-emerald-800">Inv #: <span class="font-mono font-semibold">{{ $tx->physical_invoice_number }}</span></p>
                                        @endif
                                        @if ($tx->ticket_number)
                                            <p class="mt-1 text-[11px] font-semibold text-amber-700">On-site ticket</p>
                                        @endif
                                    </td>
                                    <td class="text-xs">{{ $tx->typeLabel() }}</td>
                                    <td class="text-xs font-semibold">{{ str($tx->payment_channel)->headline() }}</td>
                                    <td class="font-bold text-slate-900">₱{{ number_format((float) $tx->amount, 2) }}</td>
                                    <td>
                                        <span class="inline-flex rounded px-2 py-0.5 text-xs font-bold {{ $tx->status === 'verified' ? 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200' : ($tx->status === 'pending_verification' ? 'bg-amber-50 text-amber-800 ring-1 ring-amber-200' : 'bg-rose-50 text-rose-800 ring-1 ring-rose-200') }}">
                                            {{ $tx->statusLabel() }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="py-8 text-center text-slate-500">
                                        <p class="font-bold text-slate-900">No payment transactions recorded yet</p>
                                        <p class="mt-1 text-xs">{{ $canSubmitPayment ? 'Generate an on-site ticket below or complete an online payment.' : 'Contact the cashier if a payment is missing from this record.' }}</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($canSubmitPayment)
                <!-- Generate On-Site Payment Ticket -->
                <section id="onsite-ticket" class="dashboard-panel space-y-4 border-2 border-purple-100">
                    <header class="border-b border-slate-100 pb-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="text-base font-bold text-slate-950">Generate On-Site Payment Ticket</h2>
                                <p class="mt-1 text-xs text-slate-500">Create a ticket before visiting MCARE. The ticket is saved for the admin cashier queue; it is not marked paid until the cashier verifies the actual OR.</p>
                            </div>
                            <x-dashboard-icon name="file-invoice" class="hidden h-5 w-5 shrink-0 text-purple-700 sm:block" />
                        </div>
                    </header>

                    @if ($activeOnsiteTicket)
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                            <div class="flex items-start gap-3">
                                <x-dashboard-icon name="clock" class="mt-0.5 h-5 w-5 shrink-0 text-amber-700" />
                                <div class="min-w-0 flex-1">
                                    <p class="font-bold">Ticket waiting for cashier verification</p>
                                    <p class="mt-1 text-xs text-amber-800">Present this ticket number at MCARE. The admin will attach the Official Receipt and Physical Invoice numbers after receiving your payment.</p>
                                    <dl class="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-3">
                                        <div><dt class="text-amber-700">Ticket number</dt><dd class="mt-1 break-all font-mono font-bold">{{ $activeOnsiteTicket->ticket_number }}</dd></div>
                                        <div><dt class="text-amber-700">Amount</dt><dd class="mt-1 font-bold">₱{{ number_format((float) $activeOnsiteTicket->amount, 2) }}</dd></div>
                                        <div><dt class="text-amber-700">Purpose</dt><dd class="mt-1 font-semibold">{{ $activeOnsiteTicket->typeLabel() }}</dd></div>
                                    </dl>
                                </div>
                            </div>
                        </div>
                    @elseif ($balance > 0)
                        <form method="POST" action="{{ route('trainee.payments.tickets.store') }}" data-single-action data-submit-label="Generating ticket..." class="space-y-4">
                            @csrf
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="ticket-transaction-type" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Payment purpose</label>
                                    <select id="ticket-transaction-type" name="transaction_type" class="form-field" required>
                                        @if (! $application->isDownpaymentSatisfied())
                                            <option value="downpayment">Downpayment (₱{{ number_format($downpayment, 2) }})</option>
                                        @endif
                                        <option value="installment">Installment / custom amount</option>
                                        <option value="balance_settlement">Pay remaining balance</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="ticket-amount" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Ticket amount (PHP)</label>
                                    <div class="relative">
                                        <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-sm font-bold text-slate-500">₱</span>
                                        <input id="ticket-amount" name="amount" type="number" step="0.01" min="1" max="{{ number_format($balance, 2, '.', '') }}" required class="form-field pl-8" value="{{ old('amount', number_format($ticketDefaultAmount, 2, '.', '')) }}">
                                    </div>
                                    <p class="mt-1 text-[11px] text-slate-400">Maximum remaining balance: ₱{{ number_format($balance, 2) }}</p>
                                </div>
                            </div>
                            <button type="submit" class="primary-action w-full sm:w-auto">
                                <x-dashboard-icon name="file-invoice" class="h-4 w-4" />
                                <span>Generate Payment Ticket</span>
                            </button>
                        </form>
                    @else
                        <p class="text-sm font-semibold text-emerald-700">No ticket is needed because your recorded tuition balance is fully settled.</p>
                    @endif

                    <details class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                        <summary class="cursor-pointer text-xs font-bold text-slate-700">Already paid at the cashier? Submit receipt proof</summary>
                        <form method="POST" action="{{ route('trainee.payments.upload-proof') }}" enctype="multipart/form-data" class="mt-4 space-y-4">
                            @csrf
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="trainee-amount" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Amount paid (PHP)</label>
                                    <input id="trainee-amount" name="amount" type="number" step="0.01" min="1" max="100000" required class="form-field" placeholder="e.g. 2000.00" value="{{ old('amount') }}">
                                </div>
                                <div>
                                    <label for="trainee-or-number" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Official Receipt (OR) number</label>
                                    <input id="trainee-or-number" name="or_number" required maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" class="form-field font-mono" placeholder="e.g. OR-89412" value="{{ old('or_number') }}">
                                </div>
                            </div>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="trainee-tx-type" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Payment purpose</label>
                                    <select id="trainee-tx-type" name="transaction_type" class="form-field" required>
                                        <option value="downpayment">Downpayment</option>
                                        <option value="installment">Monthly Installment</option>
                                        <option value="full_payment">Full Tuition Payment</option>
                                        <option value="balance_settlement">Balance Settlement</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="trainee-paid-at" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Date on receipt</label>
                                    <input id="trainee-paid-at" name="paid_at" type="date" required max="{{ now()->toDateString() }}" class="form-field" value="{{ old('paid_at', now()->toDateString()) }}">
                                </div>
                            </div>
                            <div>
                                <label for="trainee-receipt-proof" class="mb-1.5 block text-xs font-bold uppercase text-slate-600">Receipt photo/document</label>
                                <input id="trainee-receipt-proof" name="receipt_proof" type="file" required accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-field max-w-full file:mr-3 file:rounded-lg file:border-0 file:bg-purple-50 file:px-3 file:py-1 file:text-xs file:font-semibold file:text-purple-700 hover:file:bg-purple-100">
                                <p class="mt-1 text-[11px] text-slate-500">PDF or clear JPG, PNG, or WebP; maximum 10 MB.</p>
                            </div>
                            <button type="submit" class="secondary-action w-full sm:w-auto">Submit receipt proof</button>
                        </form>
                    </details>
                </section>

                <!-- Online Payment Portal -->
                <div id="online-checkout" class="dashboard-panel space-y-4 border-2 border-sky-100">
                    <div class="flex items-center gap-2.5 text-slate-900">
                        <x-dashboard-icon name="credit-card" class="h-5 w-5 text-sky-700" />
                        <h3 class="font-bold text-sm">Online Payment Portal</h3>
                    </div>
                    <p class="text-xs leading-5 text-slate-600">
                        Pay securely online using PayMongo. Supports GCash, Maya, QR Ph, and Credit/Debit cards. Your payment ledger updates immediately upon completion.
                    </p>

                    @if ($balance <= 0)
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs font-semibold text-emerald-900 flex items-center gap-2">
                            <x-dashboard-icon name="circle-check" class="h-4 w-4 text-emerald-600 shrink-0" />
                            <span>Program tuition is fully settled. No online payment required.</span>
                        </div>
                    @else
                        <form method="POST" action="{{ route('trainee.payments.checkout') }}" data-single-action data-submit-label="Connecting to PayMongo..." class="space-y-3">
                            @csrf
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label for="online-transaction-type" class="mb-1 block text-[11px] font-bold uppercase text-slate-600">Payment purpose</label>
                                    <select id="online-transaction-type" name="transaction_type" class="form-field text-xs" required>
                                        @if (! $application->isDownpaymentSatisfied())
                                            <option value="downpayment" data-suggested="{{ number_format($downpayment, 2, '.', '') }}">Downpayment (₱{{ number_format($downpayment, 2) }})</option>
                                        @endif
                                        <option value="installment" data-suggested="{{ number_format(min($balance, 5000), 2, '.', '') }}" selected>Tuition installment / Custom amount</option>
                                        <option value="balance_settlement" data-suggested="{{ number_format($balance, 2, '.', '') }}">Full balance settlement (₱{{ number_format($balance, 2) }})</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="online-amount" class="mb-1 block text-[11px] font-bold uppercase text-slate-600">Amount (PHP)</label>
                                    <div class="relative">
                                        <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-xs font-bold text-slate-500">₱</span>
                                        <input id="online-amount" name="amount" type="number" step="0.01" min="1" max="{{ number_format($balance, 2, '.', '') }}" required class="form-field pl-7 text-xs font-bold" value="{{ old('amount', number_format($ticketDefaultAmount, 2, '.', '')) }}">
                                    </div>
                                    <p class="mt-1 text-[10px] text-slate-400">Remaining balance: ₱{{ number_format($balance, 2) }}</p>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 py-1">
                                <span class="font-medium text-slate-400">Accepted:</span>
                                <span class="rounded bg-sky-50 px-1.5 py-0.5 text-[10px] font-bold text-sky-800">GCash</span>
                                <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800">Maya</span>
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-700">Cards</span>
                                <span class="rounded bg-purple-50 px-1.5 py-0.5 text-[10px] font-bold text-purple-800">QR Ph</span>
                            </div>
                            <button type="submit" class="primary-action w-full sm:w-auto justify-center !bg-sky-600 hover:!bg-sky-700 text-white">
                                <x-dashboard-icon name="arrow-up-right-from-square" class="h-4 w-4" />
                                <span>Open PayMongo Checkout</span>
                            </button>
                        </form>
                    @endif
                </div>
            @endif
        </div>

        <!-- Secondary Column: Live Automatic SOA Preview on Tablet/Laptop (md+) & Click-to-Preview Card on Phone (<md) -->
        <aside class="space-y-6 md:col-span-6 lg:col-span-5">
            <!-- Official Statement of Account (SOA) Panel -->
            <div class="dashboard-panel space-y-4 border-2 border-emerald-200/80 bg-gradient-to-b from-emerald-50/50 to-white">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2 text-slate-900">
                        <x-dashboard-icon name="file-text" class="h-5 w-5 text-emerald-700" />
                        <h3 class="font-bold text-sm">Statement of Account (SOA)</h3>
                    </div>
                    <span class="hidden md:inline-flex rounded bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">Live Preview</span>
                </div>

                <!-- Compact Breakdown (always visible; primary view on phone before clicking Preview SOA) -->
                <div class="rounded-xl border border-emerald-100 bg-white p-3 space-y-1.5 text-xs">
                    <div class="flex justify-between text-slate-600">
                        <span>Total Program Fee:</span>
                        <strong class="text-slate-900">₱{{ number_format((float) ($application->total_program_fee ?? 22000.00), 2) }}</strong>
                    </div>
                    @if ((float) ($application->owwa_deduction ?? 0) > 0)
                        <div class="flex justify-between text-emerald-700">
                            <span>Less OWWA Subsidy:</span>
                            <strong>-₱{{ number_format((float) $application->owwa_deduction, 2) }}</strong>
                        </div>
                        <div class="flex justify-between border-t border-slate-100 pt-1 font-bold text-slate-900">
                            <span>Total Amount Due:</span>
                            <span>₱{{ number_format($application->netAmountDue(), 2) }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between text-slate-600">
                        <span>Payments Credited:</span>
                        <strong class="text-emerald-700">₱{{ number_format((float) ($application->total_paid_amount ?? 0), 2) }}</strong>
                    </div>
                    <div class="flex justify-between border-t border-slate-100 pt-1 font-bold">
                        <span class="text-slate-700">Outstanding:</span>
                        <span class="{{ $application->remainingBalance() <= 0 ? 'text-emerald-700' : 'text-amber-700' }}">₱{{ number_format($application->remainingBalance(), 2) }}</span>
                    </div>
                </div>

                <!-- Automatic Live SOA Preview on Tablet & Laptop (>= 768px only) -->
                <div class="hidden md:flex h-[540px] flex-col overflow-hidden rounded-xl border border-slate-200">
                    <x-soa-preview
                        id="trainee-soa-desktop-viewer"
                        :url="$soaPreviewUrl"
                        auto-media="(min-width: 768px)"
                        :lazy="false"
                        :revision="$soaRevision"
                    />
                </div>

                <!-- Action Buttons (Phone: click "Preview SOA" to open modal; Tablet/Laptop: Expand Full Preview + Open/Download) -->
                <div class="space-y-2">
                    <button type="button" id="btn-open-trainee-soa" class="secondary-action w-full justify-center" aria-haspopup="dialog" aria-controls="trainee-soa-modal">
                        <x-dashboard-icon name="eye" class="h-4 w-4 shrink-0 text-emerald-700" />
                        <span class="md:hidden">Preview SOA</span>
                        <span class="hidden md:inline">Expand Full-Screen Preview</span>
                    </button>

                    <div class="grid grid-cols-2 gap-2">
                        <a href="{{ $soaPreviewUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-[42px] items-center justify-center gap-1 rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition" title="Open PDF in new tab">
                            <x-dashboard-icon name="arrow-up-right-from-square" class="h-3.5 w-3.5" />
                            <span>Open Tab</span>
                        </a>

                        <a href="{{ $soaDownloadUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-[42px] items-center justify-center gap-1 rounded-lg bg-emerald-700 px-2 py-2 text-xs font-bold text-white hover:bg-emerald-800 transition" title="Download official Statement of Account PDF">
                            <x-dashboard-icon name="download" class="h-3.5 w-3.5" />
                            <span>Download PDF</span>
                        </a>
                    </div>
                </div>
            </div>

            @if ($canSubmitPayment || $activeOnsiteTicket || $application->payment_reference || $application->payment_receipt_number)
                <!-- Official On-Site Payment Slip Card -->
                <div class="dashboard-panel space-y-4 border-2 border-purple-200/80 bg-gradient-to-b from-purple-50/50 to-white">
                    <div class="flex items-center gap-2.5 text-slate-900">
                        <x-dashboard-icon name="receipt" class="h-5 w-5 text-purple-700" />
                        <h3 class="font-bold text-sm">Official On-Site Payment Slip</h3>
                    </div>

                    @if ($activeOnsiteTicket)
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 space-y-2 text-xs">
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-amber-800">Ticket number:</span>
                                <strong class="break-all text-right font-mono text-amber-950">{{ $activeOnsiteTicket->ticket_number }}</strong>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-amber-800">Cashier amount:</span>
                                <strong class="text-amber-950">₱{{ number_format((float) $activeOnsiteTicket->amount, 2) }}</strong>
                            </div>
                            <div class="flex items-center justify-between gap-3 border-t border-amber-200 pt-1.5">
                                <span class="text-amber-800">Status:</span>
                                <strong class="text-amber-950">Waiting for admin</strong>
                            </div>
                        </div>
                        <p class="text-xs leading-5 text-slate-600">Show this ticket number at the MCARE cashier. Once verified, the admin will attach the official receipt number to your payment history.</p>
                        <a href="{{ route('payment.receipt') }}" target="_blank" rel="noopener noreferrer" class="secondary-action w-full justify-center">
                            <x-dashboard-icon name="print" class="h-4 w-4" />
                            <span>Print ticket</span>
                        </a>
                    @elseif ($application->payment_reference || $application->payment_receipt_number)
                        <div class="rounded-xl border border-purple-100 bg-white p-3.5 space-y-2 text-xs">
                            <div class="flex items-start justify-between gap-3">
                                <span class="shrink-0 text-slate-500">Reference #:</span>
                                <strong class="min-w-0 break-all text-right font-mono font-bold text-purple-950">{{ $application->payment_reference ?: $application->payment_receipt_number }}</strong>
                            </div>
                            @if ($application->payment_receipt_number && $application->payment_receipt_number !== $application->payment_reference)
                                <div class="flex items-start justify-between gap-3">
                                    <span class="shrink-0 text-slate-500">Official Receipt:</span>
                                    <span class="min-w-0 break-all text-right font-mono text-[11px] text-slate-700">{{ $application->payment_receipt_number }}</span>
                                </div>
                            @endif
                            <div class="flex items-center justify-between gap-3 border-t border-slate-100 pt-1.5">
                                <span class="text-slate-500">Amount for Cashier:</span>
                                <strong class="font-bold text-slate-900">PHP {{ number_format((float) ($application->total_paid_amount > 0 ? $application->remainingBalance() : ($application->downpayment_amount ?? 2000.00)), 2) }}</strong>
                            </div>
                        </div>

                        <div class="space-y-2 pt-1">
                            <a href="{{ route('payment.receipt') }}" target="_blank" rel="noopener noreferrer" class="primary-action w-full">
                                <x-dashboard-icon name="print" class="h-4 w-4 shrink-0" />
                                <span>View & Print Official Slip</span>
                            </a>
                            <a href="{{ route('payment.receipt.download') }}" class="secondary-action w-full">
                                <x-dashboard-icon name="download" class="h-4 w-4 shrink-0" />
                                <span>Download Slip</span>
                            </a>
                        </div>
                    @elseif ($canSubmitPayment)
                        <p class="text-xs leading-5 text-slate-600">
                            Generate a server-backed on-site ticket from the payment panel. The same ticket will appear in the admin cashier queue.
                        </p>
                        <a href="#onsite-ticket" class="primary-action w-full justify-center">
                            <x-dashboard-icon name="file-invoice" class="h-4 w-4" />
                            <span>Generate On-Site Ticket</span>
                        </a>
                    @endif
                </div>
            @endif

            @if ($canSubmitPayment)
                <div class="dashboard-panel space-y-4">
                    <div class="flex items-center gap-2.5 text-slate-900">
                        <x-dashboard-icon name="building-columns" class="h-5 w-5 text-purple-700" />
                        <h3 class="font-bold text-sm">On-Site Payment Guidelines</h3>
                    </div>
                    <p class="text-xs leading-5 text-slate-600">
                        You can pay in person at the MCARE Training Center finance desk during office hours.
                    </p>
                    <div class="rounded-xl bg-slate-50 p-3.5 space-y-2 text-xs text-slate-700">
                        <p><strong>Office:</strong> MCARE Admin &amp; Cashier Office</p>
                        <p><strong>Schedule:</strong> Mon – Sat, 8:00 AM – 5:00 PM</p>
                        <p><strong>Accepted:</strong> Cash, Check, On-site GCash</p>
                        <p class="text-[11px] text-amber-800">Always ensure you receive a printed Official Receipt (OR) and Physical Service Invoice.</p>
                    </div>
                </div>
            @endif
        </aside>
    </div>

    <!-- Statement of Account (SOA) Modal (Phone Click-to-Preview & Desktop Full-Screen Expand) -->
    <dialog id="trainee-soa-modal" closedby="any" aria-labelledby="trainee-soa-title" class="fixed inset-0 z-50 m-auto h-[94dvh] max-h-[94dvh] w-[calc(100vw-1rem)] max-w-5xl overflow-hidden rounded-2xl border border-slate-200 bg-white p-0 shadow-2xl backdrop:bg-slate-950/60 open:flex open:flex-col sm:h-[92dvh] sm:max-h-[92dvh] sm:w-[min(96vw,64rem)]">
        <div class="flex items-center justify-between gap-2 sm:gap-3 border-b border-slate-200 bg-slate-50/90 px-3 py-2.5 sm:px-6 sm:py-3.5">
            <div class="flex items-center gap-2 sm:gap-2.5 min-w-0">
                <x-dashboard-icon name="file-text" class="h-5 w-5 shrink-0 text-emerald-700" />
                <div class="min-w-0">
                    <h3 id="trainee-soa-title" class="text-xs sm:text-sm font-bold text-slate-900 truncate">Statement of Account (SOA)</h3>
                    <p class="text-[11px] text-slate-500 truncate">
                        @if ($soaShowTraineeId && $application->trainee_id_number)
                            ID: <span class="font-mono font-bold text-purple-900">{{ $application->trainee_id_number }}</span>
                        @else
                            Enrollment: <span class="font-mono font-bold text-purple-900">{{ $application->enrollment_number }}</span>
                        @endif
                    </p>
                </div>
            </div>
            <div class="flex shrink-0 items-center gap-1.5 sm:gap-2">
                <a href="{{ $soaPreviewUrl }}" target="_blank" rel="noopener noreferrer" aria-label="Open SOA PDF in new tab" title="Open in new tab" class="secondary-action inline-flex min-h-[38px] items-center justify-center gap-1 px-2.5 py-1.5 text-xs sm:px-3">
                    <x-dashboard-icon name="arrow-up-right-from-square" class="h-3.5 w-3.5 shrink-0" />
                    <span class="hidden sm:inline">Open Tab</span>
                </a>
                <a href="{{ $soaDownloadUrl }}" target="_blank" rel="noopener noreferrer" class="primary-action bg-emerald-700 hover:bg-emerald-800 ring-emerald-300 inline-flex min-h-[38px] items-center justify-center gap-1 px-2.5 py-1.5 text-xs sm:px-3">
                    <x-dashboard-icon name="download" class="h-3.5 w-3.5 shrink-0" />
                    <span class="hidden sm:inline">Download PDF</span>
                    <span class="sm:hidden">PDF</span>
                </a>
                <button type="button" data-close-trainee-soa class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-100" aria-label="Close Statement of Account modal">
                    <x-dashboard-icon name="xmark" class="h-4 w-4" />
                </button>
            </div>
        </div>
        <div class="flex min-h-0 flex-1 flex-col p-1.5 sm:p-3">
            <x-soa-preview
                id="trainee-soa-modal-viewer"
                :url="$soaPreviewUrl"
                :lazy="true"
                :revision="$soaRevision"
            />
        </div>
    </dialog>
</section>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const onlineTypeSelect = document.getElementById('online-transaction-type');
        const onlineAmountInput = document.getElementById('online-amount');
        if (onlineTypeSelect && onlineAmountInput) {
            onlineTypeSelect.addEventListener('change', () => {
                const opt = onlineTypeSelect.selectedOptions[0];
                if (opt && opt.dataset.suggested) {
                    onlineAmountInput.value = opt.dataset.suggested;
                }
            });
        }

        const onsiteTypeSelect = document.getElementById('ticket-transaction-type');
        const onsiteAmountInput = document.getElementById('ticket-amount');
        if (onsiteTypeSelect && onsiteAmountInput) {
            onsiteTypeSelect.addEventListener('change', () => {
                const opt = onsiteTypeSelect.selectedOptions[0];
                if (opt && opt.value === 'balance_settlement') {
                    onsiteAmountInput.value = '{{ number_format($balance, 2, '.', '') }}';
                } else if (opt && opt.value === 'downpayment') {
                    onsiteAmountInput.value = '{{ number_format($downpayment, 2, '.', '') }}';
                }
            });
        }

        // SOA Modal open/close (Phone click-to-preview & Desktop expand)
        const soaModal = document.getElementById('trainee-soa-modal');
        const modalViewer = document.getElementById('trainee-soa-modal-viewer');
        const desktopViewer = document.getElementById('trainee-soa-desktop-viewer');
        const root = document.querySelector('[data-trainee-payments]');
        const revisionUrl = root?.dataset.soaRevisionUrl || '';
        let activeRevision = root?.dataset.soaRevision || '';

        const pollRevision = async () => {
            if (!revisionUrl || document.hidden) return;
            const isDesktopVisible = window.matchMedia('(min-width: 768px)').matches;
            const isModalOpen = Boolean(soaModal?.open);
            if (!isDesktopVisible && !isModalOpen) return;

            try {
                const response = await fetch(revisionUrl, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!response.ok) return;
                const payload = await response.json();
                if (typeof payload?.revision === 'string' && payload.revision !== '' && payload.revision !== activeRevision) {
                    activeRevision = payload.revision;
                    if (root) root.dataset.soaRevision = activeRevision;
                    desktopViewer?.dispatchEvent(new CustomEvent('pdf-viewer:refresh', { detail: { revision: activeRevision } }));
                    modalViewer?.dispatchEvent(new CustomEvent('pdf-viewer:refresh', { detail: { revision: activeRevision } }));
                }
            } catch {
                // Silent retry on next interval
            }
        };

        document.querySelectorAll('#btn-open-trainee-soa, [data-open-trainee-soa]').forEach((trigger) => {
            trigger.addEventListener('click', () => {
                if (!soaModal || typeof soaModal.showModal !== 'function') return;
                soaModal.showModal();
                modalViewer?.dispatchEvent(new CustomEvent('pdf-viewer:open'));
                pollRevision();
            });
        });

        document.querySelectorAll('[data-close-trainee-soa]').forEach((btn) => {
            btn.addEventListener('click', () => soaModal?.close());
        });

        if (revisionUrl) {
            window.setInterval(pollRevision, 45000);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) {
                    pollRevision();
                }
            });
        }
    });
</script>
@endsection
