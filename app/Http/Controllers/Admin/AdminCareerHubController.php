<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\AlumniProfile;
use App\Models\CareerInquiry;
use App\Models\CareerOpportunity;
use App\Models\EnrollmentApplication;
use App\Models\User;
use App\Notifications\CareerApplicationDecided;
use App\Notifications\CareerAwarded;
use App\Notifications\CareerCertificateReturned;
use App\Services\CareerGraduateNotifier;
use App\Services\Notifications\NotificationHub;
use App\Services\SemaphoreSmsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AdminCareerHubController extends Controller
{
    public function __construct(
        private readonly CareerGraduateNotifier $graduateNotifier,
    ) {}

    public function index(Request $request): View
    {
        $jobSearch = trim((string) $request->query('job_search', ''));
        $jobStatus = trim((string) $request->query('job_status', ''));
        $inquirySearch = trim((string) $request->query('inquiry_search', ''));
        $inquiryStatus = trim((string) $request->query('inquiry_status', ''));

        $jobsQuery = CareerOpportunity::query()
            ->with('creator')
            ->withCount('inquiries')
            ->when($jobSearch !== '', fn ($query) => $query->where(function ($inner) use ($jobSearch) {
                $inner->where('title', 'like', '%'.$jobSearch.'%')
                    ->orWhere('estimated_salary', 'like', '%'.$jobSearch.'%')
                    ->orWhere('condition_summary', 'like', '%'.$jobSearch.'%');
            }))
            ->when($jobStatus === 'published', fn ($query) => $query->where('is_published', true))
            ->when($jobStatus === 'draft', fn ($query) => $query->where('is_published', false))
            ->latest('created_at');

        $inquiriesQuery = CareerInquiry::query()
            ->with(['graduate', 'opportunity', 'reviewer'])
            ->when($inquirySearch !== '', fn ($query) => $query->where(function ($inner) use ($inquirySearch) {
                $inner->where('name', 'like', '%'.$inquirySearch.'%')
                    ->orWhere('email', 'like', '%'.$inquirySearch.'%')
                    ->orWhere('contact_number', 'like', '%'.$inquirySearch.'%')
                    ->orWhereHas('opportunity', fn ($opp) => $opp->where('title', 'like', '%'.$inquirySearch.'%'));
            }))
            ->when($inquiryStatus === 'cert_pending', fn ($query) => $query
                ->where('status', CareerInquiry::STATUS_APPROVED)
                ->where('certificate_status', CareerInquiry::CERT_PENDING_REVIEW))
            ->when(array_key_exists($inquiryStatus, CareerInquiry::statuses()), fn ($query) => $query->where('status', $inquiryStatus))
            ->latest();

        return view('admin.learning.alumni-jobs', [
            'alumniAccounts' => $this->graduateQuery()->count(),
            'availableAlumni' => $this->graduateQuery()
                ->whereHas('alumniProfile', fn ($query) => $query->where('is_available_for_duty', true))
                ->count(),
            'publishedJobs' => CareerOpportunity::query()->visibleToAlumni()->count(),
            'draftJobs' => CareerOpportunity::query()->where('is_published', false)->count(),
            'jobs' => $jobsQuery->paginate(12)->withQueryString(),
            'inquiries' => $inquiriesQuery->paginate(8, ['*'], 'inquiry_page')->withQueryString(),
            'pendingInquiryCount' => CareerInquiry::query()
                ->where('status', CareerInquiry::STATUS_PENDING)
                ->count(),
            'pendingCertCount' => CareerInquiry::query()
                ->where('status', CareerInquiry::STATUS_APPROVED)
                ->where('certificate_status', CareerInquiry::CERT_PENDING_REVIEW)
                ->count(),
            'inquiryStatuses' => CareerInquiry::statuses(),
            'alumniRoster' => $this->graduateQuery()
                ->with('alumniProfile')
                ->orderBy('name')
                ->simplePaginate(10, ['*'], 'alumni_page')
                ->withQueryString(),
            'patientGenders' => CareerOpportunity::patientGenders(),
            'mobilityStatuses' => CareerOpportunity::mobilityStatuses(),
            'jobSearch' => $jobSearch,
            'jobStatus' => $jobStatus,
            'inquirySearch' => $inquirySearch,
            'inquiryStatus' => $inquiryStatus,
        ]);
    }

    public function preview(Request $request): View
    {
        AdminActivityLog::record($request->user(), 'career.portal.previewed');

        return view('admin.learning.alumni-preview', [
            'isAdminPreview' => true,
            'jobs' => CareerOpportunity::query()
                ->visibleToAlumni()
                ->orderBy('estimated_start_date')
                ->latest('published_at')
                ->paginate(12),
            'unreadNotifications' => 0,
            'alumniProfile' => null,
            'applicationStatuses' => [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatedPayload($request, 'careerCreate');
        $shouldPublish = $request->boolean('is_published');

        $opportunity = CareerOpportunity::create([
            ...$this->careerAttributes($validated),
            ...$this->smsAttributes($request, $validated),
            ...$this->compatibilityFields(),
            'created_by_id' => $request->user()->id,
            'is_published' => $shouldPublish,
            'published_at' => $shouldPublish ? now() : null,
        ]);

        AdminActivityLog::record($request->user(), 'career.opportunity.created', $opportunity, [
            'estimated_start_date' => $opportunity->estimated_start_date?->toDateString(),
            'patient_gender' => $opportunity->patient_gender,
            'mobility_status' => $opportunity->mobility_status,
            'published' => $opportunity->is_published,
            'sms_mode' => $opportunity->sms_mode,
        ]);

        return redirect()->route('admin.learning.alumni-jobs')->with('saved', $this->afterSave($opportunity, $shouldPublish, publishedNow: $shouldPublish));
    }

    public function update(Request $request, CareerOpportunity $careerOpportunity): RedirectResponse
    {
        $validated = $this->validatedPayload($request, 'careerEdit', $careerOpportunity);
        $wasPublished = $careerOpportunity->is_published;
        $shouldPublish = $request->boolean('is_published');

        $careerOpportunity->fill([
            ...$this->careerAttributes($validated),
            ...$this->smsAttributes($request, $validated, $careerOpportunity),
            ...$this->compatibilityFields(),
            'is_published' => $shouldPublish,
            'published_at' => $shouldPublish
                ? ($careerOpportunity->published_at ?: now())
                : null,
        ]);

        // Retire legacy contact and free-form fields when an old listing is reviewed.
        $careerOpportunity->forceFill([
            'location' => null,
            'employment_type' => null,
            'requirements' => null,
            'application_url' => null,
            'application_email' => null,
            'application_deadline' => null,
        ])->save();

        AdminActivityLog::record($request->user(), 'career.opportunity.updated', $careerOpportunity, [
            'estimated_start_date' => $careerOpportunity->estimated_start_date?->toDateString(),
            'patient_gender' => $careerOpportunity->patient_gender,
            'mobility_status' => $careerOpportunity->mobility_status,
            'published' => $careerOpportunity->is_published,
        ]);

        return redirect()->route('admin.learning.alumni-jobs')->with('saved', $this->afterSave(
            $careerOpportunity,
            $shouldPublish,
            publishedNow: ! $wasPublished && $shouldPublish,
        ));
    }

    public function retrySms(Request $request, CareerOpportunity $careerOpportunity): RedirectResponse
    {
        abort_unless($careerOpportunity->canRetrySms(), 422);

        $careerOpportunity->forceFill(['sms_last_error' => null])->save();
        $sms = $this->graduateNotifier->sendDueSms($careerOpportunity->fresh());
        $fresh = $careerOpportunity->fresh();

        AdminActivityLog::record($request->user(), 'career.opportunity.sms_retried', $fresh, [
            'delivered' => $sms['delivered'],
            'sent' => $sms['sent'],
            'error' => $fresh->sms_last_error,
        ]);

        return redirect()->route('admin.learning.alumni-jobs')
            ->with('saved', trim('SMS retry completed. '.$this->smsFlash($fresh, $sms)));
    }

    public function destroy(Request $request, CareerOpportunity $careerOpportunity): RedirectResponse
    {
        $label = $careerOpportunity->listingTitle();

        $careerOpportunity->inquiries()->get()->each(function (CareerInquiry $inquiry): void {
            $inquiry->deleteStoredFiles();
        });

        AdminActivityLog::record($request->user(), 'career.opportunity.deleted', $careerOpportunity, [
            'title' => $label,
            'estimated_start_date' => $careerOpportunity->estimated_start_date?->toDateString(),
        ]);

        $careerOpportunity->delete();

        return redirect()->route('admin.learning.alumni-jobs')->with('saved', "{$label} was removed.");
    }

    public function updateInquiry(Request $request, CareerInquiry $careerInquiry): RedirectResponse
    {
        $validated = $this->validateReview($request, [
            'status' => ['required', Rule::in(array_keys(CareerInquiry::statuses()))],
            'admin_notes' => ['nullable', 'string', 'max:1000', 'not_regex:/[<>]/u'],
        ]);

        $filesToCleanup = [];
        $notSelected = collect();
        $filledOpening = false;
        $rejectedNow = false;

        $careerInquiry = DB::transaction(function () use ($request, $careerInquiry, $validated, &$filesToCleanup, &$notSelected, &$filledOpening, &$rejectedNow): CareerInquiry {
            $lockedInquiry = CareerInquiry::query()
                ->with('opportunity')
                ->lockForUpdate()
                ->findOrFail($careerInquiry->id);

            $previousStatus = $lockedInquiry->status;
            $filledOpening = $validated['status'] === CareerInquiry::STATUS_APPROVED
                && $previousStatus !== CareerInquiry::STATUS_APPROVED;
            $rejectedNow = $validated['status'] === CareerInquiry::STATUS_REJECTED
                && $previousStatus !== CareerInquiry::STATUS_REJECTED;

            $lockedOpportunity = $lockedInquiry->career_opportunity_id
                ? CareerOpportunity::query()->lockForUpdate()->find($lockedInquiry->career_opportunity_id)
                : null;

            if ($filledOpening && $lockedOpportunity) {
                $alreadyApproved = CareerInquiry::query()
                    ->where('career_opportunity_id', $lockedOpportunity->id)
                    ->whereKeyNot($lockedInquiry->id)
                    ->where('status', CareerInquiry::STATUS_APPROVED)
                    ->exists();

                if ($alreadyApproved) {
                    throw (ValidationException::withMessages([
                        'status' => 'Another applicant was already approved for this career opening.',
                    ]))->redirectTo($this->reviewUrl($request));
                }
            }

            $lockedInquiry->fill([
                'status' => $validated['status'],
                'admin_notes' => $validated['admin_notes'] ?? null,
            ]);

            if ($validated['status'] === CareerInquiry::STATUS_PENDING) {
                if (is_string($certPath = data_get($lockedInquiry->placement_certificate, 'path')) && $certPath !== '') {
                    $filesToCleanup[] = $certPath;
                }
                $lockedInquiry->reviewed_at = null;
                $lockedInquiry->reviewed_by_id = null;
                $lockedInquiry->certificate_status = null;
                $lockedInquiry->placement_certificate = null;
                $lockedInquiry->certificate_admin_notes = null;
                $lockedInquiry->certificate_reviewed_at = null;
                $lockedInquiry->certificate_reviewed_by_id = null;
            } else {
                $lockedInquiry->reviewed_at = $lockedInquiry->reviewed_at ?: now();
                $lockedInquiry->reviewed_by_id = $request->user()->id;

                if ($filledOpening) {
                    if (is_string($certPath = data_get($lockedInquiry->placement_certificate, 'path')) && $certPath !== '') {
                        $filesToCleanup[] = $certPath;
                    }
                    $lockedInquiry->certificate_status = CareerInquiry::CERT_AWAITING_UPLOAD;
                    $lockedInquiry->placement_certificate = null;
                    $lockedInquiry->certificate_admin_notes = null;
                    $lockedInquiry->certificate_reviewed_at = null;
                    $lockedInquiry->certificate_reviewed_by_id = null;
                }
            }

            $lockedInquiry->save();

            if ($filledOpening && $lockedOpportunity) {
                $others = CareerInquiry::query()
                    ->where('career_opportunity_id', $lockedOpportunity->id)
                    ->whereKeyNot($lockedInquiry->id)
                    ->where('status', CareerInquiry::STATUS_PENDING)
                    ->with(['graduate.enrollmentApplication', 'opportunity'])
                    ->lockForUpdate()
                    ->get();

                foreach ($others as $other) {
                    $note = trim((string) $other->admin_notes);
                    $other->forceFill([
                        'status' => CareerInquiry::STATUS_REJECTED,
                        'admin_notes' => trim($note."\nNot selected. The opening was filled."),
                        'reviewed_by_id' => $request->user()->id,
                        'reviewed_at' => now(),
                    ])->save();
                }

                if ($lockedOpportunity->is_published) {
                    $lockedOpportunity->forceFill(['is_published' => false])->save();
                }

                $notSelected = $others;
            }

            return $lockedInquiry->fresh(['opportunity', 'graduate.enrollmentApplication']);
        });

        if ($filesToCleanup !== []) {
            Storage::disk('local')->delete($filesToCleanup);
        }

        AdminActivityLog::record($request->user(), 'career.inquiry.updated', $careerInquiry, [
            'status' => $careerInquiry->status,
        ]);

        if ($filledOpening) {
            foreach ($notSelected as $other) {
                $this->notifyCareerDecision($other, 'not_selected', $request->user());
            }

            $this->notifyCareerDecision($careerInquiry, 'approved', $request->user());

            if ($careerInquiry->opportunity) {
                AdminActivityLog::record($request->user(), 'admin.career_opening.filled', $careerInquiry->opportunity, [
                    'approved_inquiry_id' => $careerInquiry->id,
                    'not_selected' => $notSelected->pluck('id')->all(),
                ]);
            }
        }

        if ($rejectedNow) {
            $this->notifyCareerDecision($careerInquiry, 'rejected', $request->user());
        }

        $decision = strtolower(CareerInquiry::statuses()[$careerInquiry->status]);
        $title = $careerInquiry->opportunity?->listingTitle() ?: 'this career';

        return redirect($this->reviewUrl($request))
            ->with('saved', 'Application for '.$title.' was marked '.$decision.'.');
    }

    private function notifyCareerDecision(CareerInquiry $inquiry, string $decision, User $admin): void
    {
        $graduate = $inquiry->graduate;
        $career = $inquiry->opportunity?->listingTitle() ?? 'the career';
        $message = match ($decision) {
            'approved' => 'MCARE approved your application for '.$career.'. Upload your placement certificate in the Career Hub.',
            'rejected' => 'Your MCARE Career Hub application for '.$career.' was not approved.',
            default => 'The opening for '.$career.' was filled. Your application was not selected.',
        };

        if ($graduate) {
            try {
                app(NotificationHub::class)->send($graduate, new CareerApplicationDecided($inquiry, $decision));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $number = $inquiry->contact_number
            ?: $graduate?->contact_number
            ?: $graduate?->enrollmentApplication?->contact_number;
        $sms = app(SemaphoreSmsService::class)->sendOne($number, $message, true);

        AdminActivityLog::record($admin, 'career.inquiry.notified', $inquiry, [
            'decision' => $decision,
            'email' => filled($graduate?->email),
            'sms' => $sms['sent'] ? 'sent' : ($sms['skipped'] ? 'skipped' : 'failed'),
            'sms_error' => $sms['error'],
        ]);
    }

    public function destroyInquiry(Request $request, CareerInquiry $careerInquiry): RedirectResponse
    {
        $label = $careerInquiry->opportunity?->listingTitle() ?: 'this career';

        AdminActivityLog::record($request->user(), 'career.inquiry.deleted', $careerInquiry, [
            'graduate' => $careerInquiry->name,
            'opportunity_id' => $careerInquiry->career_opportunity_id,
        ]);

        $careerInquiry->deleteStoredFiles();
        $careerInquiry->delete();

        return redirect($this->reviewUrl($request))->with('saved', 'Inquiry for '.$label.' was removed.');
    }

    public function credential(Request $request, CareerInquiry $careerInquiry, int $index)
    {
        $file = data_get($careerInquiry->credential_paths, $index);
        $path = data_get($file, 'path');
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        $name = preg_replace('/[^\x20-\x7E]/', '_', (string) data_get($file, 'name', 'credential')) ?: 'credential';

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function placementCertificate(CareerInquiry $careerInquiry)
    {
        $path = data_get($careerInquiry->placement_certificate, 'path');
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        $name = preg_replace('/[^\x20-\x7E]/', '_', (string) data_get($careerInquiry->placement_certificate, 'name', 'placement-certificate')) ?: 'placement-certificate';

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updateCertificateReview(Request $request, CareerInquiry $careerInquiry): RedirectResponse
    {
        abort_unless($careerInquiry->certificateIsPendingReview(), 404);

        $validated = $this->validateReview($request, [
            'certificate_status' => ['required', Rule::in([
                CareerInquiry::CERT_APPROVED,
                CareerInquiry::CERT_REJECTED,
            ])],
            'certificate_admin_notes' => ['nullable', 'string', 'max:1000', 'not_regex:/[<>]/u'],
        ]);

        $careerInquiry->fill([
            'certificate_status' => $validated['certificate_status'],
            'certificate_admin_notes' => $validated['certificate_admin_notes'] ?? null,
            'certificate_reviewed_at' => now(),
            'certificate_reviewed_by_id' => $request->user()->id,
        ])->save();

        $careerInquiry->loadMissing(['opportunity', 'graduate']);

        AdminActivityLog::record($request->user(), 'career.certificate.reviewed', $careerInquiry, [
            'certificate_status' => $careerInquiry->certificate_status,
        ]);

        $awarded = $validated['certificate_status'] === CareerInquiry::CERT_APPROVED;

        if ($careerInquiry->graduate) {
            try {
                app(NotificationHub::class)->send(
                    $careerInquiry->graduate,
                    $awarded ? new CareerAwarded($careerInquiry) : new CareerCertificateReturned($careerInquiry),
                );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $message = $awarded
            ? 'Placement certificate approved. This career is now awarded in the alumni career history.'
            : 'Placement certificate was returned to the alumni for resubmission.';

        return redirect($this->reviewUrl($request))->with('saved', $message);
    }

    private function reviewUrl(Request $request): string
    {
        $lastPage = max(1, (int) ceil(CareerInquiry::query()->count() / 8));
        $page = min($lastPage, max(1, $request->integer('inquiry_page', 1)));

        return route('admin.learning.alumni-jobs', $page > 1 ? ['inquiry_page' => $page] : []);
    }

    /** @param array<string, mixed> $rules */
    private function validateReview(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw (new ValidationException($validator))
                ->redirectTo($this->reviewUrl($request));
        }

        return $validator->validated();
    }

    /** @return array<string, mixed> */
    private function validatedPayload(Request $request, ?string $errorBag = null, ?CareerOpportunity $existing = null): array
    {
        $safeText = ['not_regex:/[<>]/u'];
        $existingDate = $existing?->estimated_start_date?->toDateString();
        $dateRules = ['required', 'date'];
        if (! $existing || $request->input('estimated_start_date') !== $existingDate) {
            $dateRules[] = 'after_or_equal:today';
        }

        $rules = [
            'title' => ['required', 'string', 'max:160', ...$safeText],
            'estimated_salary' => ['required', 'string', 'max:80', ...$safeText],
            'estimated_start_date' => $dateRules,
            'patient_gender' => ['required', Rule::in(array_keys(CareerOpportunity::patientGenders()))],
            'mobility_status' => ['required', Rule::in(array_keys(CareerOpportunity::mobilityStatuses()))],
            'patient_age' => ['nullable', 'integer', 'between:0,120', 'required_without_all:specific_contraptions,condition_summary'],
            'specific_contraptions' => ['nullable', 'string', 'max:255', 'required_without_all:patient_age,condition_summary', ...$safeText],
            'condition_summary' => ['nullable', 'string', 'max:500', 'required_without_all:patient_age,specific_contraptions', ...$safeText],
            'is_published' => ['nullable', 'boolean'],
            'sms_send_immediately' => ['nullable', 'boolean'],
            'sms_scheduled_at' => ['nullable', 'date', 'after_or_equal:now'],
        ];

        $messages = [
            'patient_age.required_without_all' => 'Provide at least one care detail: patient age, specific contraptions, or condition summary.',
            'specific_contraptions.required_without_all' => 'Provide at least one care detail: patient age, specific contraptions, or condition summary.',
            'condition_summary.required_without_all' => 'Provide at least one care detail: patient age, specific contraptions, or condition summary.',
        ];

        return $errorBag
            ? $request->validateWithBag($errorBag, $rules, $messages)
            : $request->validate($rules, $messages);
    }

    /** @return array<string, string> */
    private function compatibilityFields(): array
    {
        return [
            'employer' => 'MCARE-Coordinated Placement',
            'description' => 'Privacy-minimal career posting managed through the MCARE Alumni Hub.',
        ];
    }

    /** @param array<string, mixed> $validated */
    private function careerAttributes(array $validated): array
    {
        return collect($validated)->except([
            'is_published',
            'sms_send_immediately',
            'sms_scheduled_at',
        ])->all();
    }

    /** @param array<string, mixed> $validated */
    private function smsAttributes(Request $request, array $validated, ?CareerOpportunity $existing = null): array
    {
        if ($existing?->sms_sent_at) {
            return [
                'sms_mode' => $existing->sms_mode,
                'sms_scheduled_at' => $existing->sms_scheduled_at,
            ];
        }

        $immediate = $request->boolean('sms_send_immediately');
        $scheduledAt = $validated['sms_scheduled_at'] ?? null;

        return [
            'sms_mode' => $immediate
                ? CareerOpportunity::SMS_IMMEDIATE
                : (filled($scheduledAt) ? CareerOpportunity::SMS_SCHEDULED : CareerOpportunity::SMS_NONE),
            'sms_scheduled_at' => $immediate ? null : $scheduledAt,
        ];
    }

    private function afterSave(CareerOpportunity $opportunity, bool $shouldPublish, bool $publishedNow): string
    {
        $smsNote = '';

        if ($shouldPublish) {
            if ($publishedNow) {
                $this->graduateNotifier->notifyInApp($opportunity);
            }

            $sms = $this->graduateNotifier->dispatchIfDue($opportunity->fresh());
            $smsNote = $this->smsFlash($opportunity->fresh(), $sms);
        }

        if (! $shouldPublish) {
            return 'Career opportunity saved as a draft.';
        }

        $base = $publishedNow
            ? 'Career opportunity published and alumni were notified.'
            : 'Career opportunity updated and published.';

        return trim($base.' '.$smsNote);
    }

    /** @param array{sent: int, skipped: int, delivered: bool} $sms */
    private function smsFlash(CareerOpportunity $opportunity, array $sms): string
    {
        if ($opportunity->sms_mode === CareerOpportunity::SMS_NONE) {
            return '';
        }

        if ($sms['delivered'] && $opportunity->sms_mode === CareerOpportunity::SMS_SCHEDULED && $opportunity->sms_scheduled_at?->isFuture()) {
            return 'SMS scheduled for '.$opportunity->sms_scheduled_at->timezone(config('app.timezone'))->format('M d, Y g:i A').'.';
        }

        if ($sms['delivered'] && $sms['sent'] > 0) {
            $audience = $opportunity->sms_mode === CareerOpportunity::SMS_IMMEDIATE ? 'senior alumni' : 'alumni';
            $note = 'Semaphore accepted SMS for '.$sms['sent'].' '.$audience.'.';

            return $sms['skipped'] > 0
                ? $note.' '.$sms['skipped'].' '.$audience.' had no valid contact number.'
                : $note;
        }

        if ($sms['delivered']) {
            return 'No graduate contact numbers were available for SMS.';
        }

        if ($opportunity->smsNeedsReconciliation()) {
            return 'SMS submission status is unknown. Check Semaphore message history before resending.';
        }

        if (filled($opportunity->sms_last_error)) {
            return 'SMS was not sent: '.$opportunity->sms_last_error;
        }

        if ($opportunity->sms_mode === CareerOpportunity::SMS_SCHEDULED && $opportunity->sms_scheduled_at?->isFuture()) {
            return 'SMS is scheduled for '.$opportunity->sms_scheduled_at->timezone(config('app.timezone'))->format('M d, Y g:i A').'.';
        }

        return 'Graduate SMS could not be sent yet. The system will retry for graduates with contact numbers.';
    }

    private function graduateQuery()
    {
        return User::query()
            ->where(function ($query) {
                $query->where('trainee_status', EnrollmentApplication::LEARNING_GRADUATED)
                    ->orWhereHas('enrollmentApplication', fn ($enrollment) => $this->graduateScope($enrollment));
            })
            ->whereDoesntHave('enrollmentApplication', fn ($enrollment) => $enrollment->whereNotNull('archived_at'));
    }

    private function graduateScope($query)
    {
        return $query
            ->where('status', EnrollmentApplication::STATUS_APPROVED)
            ->whereNull('archived_at')
            ->where('learning_status', EnrollmentApplication::LEARNING_GRADUATED);
    }
}
