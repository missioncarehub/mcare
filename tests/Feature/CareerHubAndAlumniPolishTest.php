<?php

namespace Tests\Feature;

use App\Models\AlumniProfile;
use App\Models\CareerInquiry;
use App\Models\CareerOpportunity;
use App\Models\EnrollmentApplication;
use App\Models\User;
use App\Notifications\AlumniStandingPromoted;
use App\Notifications\CareerCertificateReturned;
use App\Services\SemaphoreSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CareerHubAndAlumniPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.semaphore.key' => 'test-semaphore-key',
            'services.semaphore.sender' => 'MCARE',
        ]);
    }

    public function test_manual_rejection_sends_not_approved_sms_instead_of_opening_filled(): void
    {
        Http::fake([
            'api.semaphore.co/*' => Http::response([['message_id' => 101, 'status' => 'Queued']], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $graduate = $this->graduatedUser('09171112222');
        $opportunity = $this->publishedOpportunity($admin);
        $inquiry = CareerInquiry::create([
            'career_opportunity_id' => $opportunity->id,
            'user_id' => $graduate->id,
            'name' => $graduate->name,
            'email' => $graduate->email,
            'contact_number' => '09171112222',
            'message' => 'Applying for this placement.',
            'status' => CareerInquiry::STATUS_PENDING,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.learning.alumni-jobs.inquiries.update', $inquiry), [
                'status' => CareerInquiry::STATUS_REJECTED,
                'admin_notes' => 'Schedule mismatch.',
            ])
            ->assertRedirect();

        Http::assertSent(function ($request): bool {
            return str_contains((string) $request['message'], 'was not approved.')
                && ! str_contains((string) $request['message'], 'was filled');
        });
    }

    public function test_double_approval_on_same_opportunity_is_blocked(): void
    {
        Http::fake([
            'api.semaphore.co/*' => Http::response([['message_id' => 102, 'status' => 'Queued']], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $gradA = $this->graduatedUser('09172223331');
        $gradB = $this->graduatedUser('09172223332');
        $opportunity = $this->publishedOpportunity($admin);

        $inquiryA = CareerInquiry::create([
            'career_opportunity_id' => $opportunity->id,
            'user_id' => $gradA->id,
            'name' => $gradA->name,
            'email' => $gradA->email,
            'contact_number' => '09172223331',
            'message' => 'Applicant A',
            'status' => CareerInquiry::STATUS_APPROVED,
            'certificate_status' => CareerInquiry::CERT_AWAITING_UPLOAD,
        ]);
        $inquiryB = CareerInquiry::create([
            'career_opportunity_id' => $opportunity->id,
            'user_id' => $gradB->id,
            'name' => $gradB->name,
            'email' => $gradB->email,
            'contact_number' => '09172223332',
            'message' => 'Applicant B',
            'status' => CareerInquiry::STATUS_PENDING,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.learning.alumni-jobs.inquiries.update', $inquiryB), [
                'status' => CareerInquiry::STATUS_APPROVED,
            ])
            ->assertSessionHasErrors('status');

        $this->assertSame(CareerInquiry::STATUS_PENDING, $inquiryB->fresh()->status);
        $this->assertSame(CareerInquiry::STATUS_APPROVED, $inquiryA->fresh()->status);
    }

    public function test_returning_placement_certificate_saves_remarks_and_notifies_graduate(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $graduate = $this->graduatedUser('09173334444');
        $opportunity = $this->publishedOpportunity($admin);
        $inquiry = CareerInquiry::create([
            'career_opportunity_id' => $opportunity->id,
            'user_id' => $graduate->id,
            'name' => $graduate->name,
            'email' => $graduate->email,
            'contact_number' => '09173334444',
            'message' => 'Ready for placement.',
            'status' => CareerInquiry::STATUS_APPROVED,
            'certificate_status' => CareerInquiry::CERT_PENDING_REVIEW,
            'placement_certificate' => ['path' => 'career-placement-certificates/test.pdf', 'name' => 'cert.pdf', 'size' => 100],
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.learning.alumni-jobs.inquiries.certificate.update', $inquiry), [
                'certificate_status' => CareerInquiry::CERT_REJECTED,
                'certificate_admin_notes' => 'Please upload a clearer scan showing the employer signature.',
            ])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $inquiry->refresh();
        $this->assertSame(CareerInquiry::CERT_REJECTED, $inquiry->certificate_status);
        $this->assertSame('Please upload a clearer scan showing the employer signature.', $inquiry->certificate_admin_notes);

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $graduate->id,
            'type' => CareerCertificateReturned::class,
        ]);
    }

    public function test_admin_can_retry_failed_sms_but_cannot_auto_retry_unknown_timeout(): void
    {
        Http::fake([
            'api.semaphore.co/*' => Http::response([['message_id' => 205, 'status' => 'Queued']], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $senior = $this->graduatedUser('09174445555');
        AlumniProfile::query()->create([
            'user_id' => $senior->id,
            'rank' => AlumniProfile::RANK_SENIOR,
            'is_available_for_duty' => true,
        ]);

        $failedOpportunity = $this->publishedOpportunity($admin, [
            'sms_mode' => CareerOpportunity::SMS_IMMEDIATE,
            'sms_last_error' => 'Temporary API 500 error.',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.learning.alumni-jobs.retry-sms', $failedOpportunity))
            ->assertRedirect()
            ->assertSessionHas('saved');

        $this->assertNotNull($failedOpportunity->fresh()->sms_sent_at);
        $this->assertNull($failedOpportunity->fresh()->sms_last_error);

        $unknownOpportunity = $this->publishedOpportunity($admin, [
            'sms_mode' => CareerOpportunity::SMS_IMMEDIATE,
            'sms_last_error' => SemaphoreSmsService::UNKNOWN_SUBMISSION_ERROR,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.learning.alumni-jobs.retry-sms', $unknownOpportunity))
            ->assertStatus(422);
    }

    public function test_admin_can_edit_past_start_date_career_and_deleting_cleans_up_local_files(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $graduate = $this->graduatedUser('09175556666');
        $pastDate = now()->subDays(5)->toDateString();
        $opportunity = $this->publishedOpportunity($admin, [
            'estimated_start_date' => $pastDate,
        ]);

        // Editing/unpublishing a past-start-date opportunity keeping its original date succeeds
        $this->actingAs($admin)
            ->patch(route('admin.learning.alumni-jobs.update', $opportunity), [
                'editing_career_id' => $opportunity->id,
                'title' => 'Updated Past Career',
                'estimated_salary' => 'PHP 18,000 / month',
                'estimated_start_date' => $pastDate,
                'patient_gender' => CareerOpportunity::GENDER_FEMALE,
                'mobility_status' => CareerOpportunity::MOBILITY_AMBULATORY,
                'patient_age' => 70,
                'is_published' => '0',
            ])
            ->assertRedirect(route('admin.learning.alumni-jobs'));

        $this->assertFalse($opportunity->fresh()->is_published);

        // Private credential & certificate headers + file cleanup on inquiry delete
        $credPath = 'career-credentials/'.$graduate->id.'/id-card.pdf';
        $certPath = 'career-placement-certificates/'.$graduate->id.'/cert.pdf';
        Storage::disk('local')->put($credPath, '%PDF-1.4 cred');
        Storage::disk('local')->put($certPath, '%PDF-1.4 cert');

        $inquiry = CareerInquiry::create([
            'career_opportunity_id' => $opportunity->id,
            'user_id' => $graduate->id,
            'name' => $graduate->name,
            'email' => $graduate->email,
            'contact_number' => '09175556666',
            'message' => 'With attachments',
            'credential_paths' => [['path' => $credPath, 'name' => 'id "card".pdf', 'size' => 12]],
            'placement_certificate' => ['path' => $certPath, 'name' => 'cert.pdf', 'size' => 12],
            'status' => CareerInquiry::STATUS_APPROVED,
            'certificate_status' => CareerInquiry::CERT_APPROVED,
        ]);

        $credResponse = $this->actingAs($graduate)
            ->get(route('trainee.applications.credential', [$inquiry, 0]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cacheControl = (string) $credResponse->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $this->actingAs($admin)
            ->delete(route('admin.learning.alumni-jobs.inquiries.destroy', $inquiry))
            ->assertRedirect();

        Storage::disk('local')->assertMissing($credPath);
        Storage::disk('local')->assertMissing($certPath);
    }

    public function test_archived_graduates_are_excluded_and_admin_can_promote_and_demote_alumni_standing(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $activeGrad = $this->graduatedUser('09176667771', 'Active Alumni');
        $archivedGrad = $this->graduatedUser('09176667772', 'Archived Alumni', archived: true);

        $this->actingAs($admin)
            ->get(route('admin.alumni.index'))
            ->assertOk()
            ->assertSee('Active Alumni')
            ->assertDontSee('Archived Alumni');

        // Promote to senior sends AlumniStandingPromoted notification
        $this->actingAs($admin)
            ->patch(route('admin.alumni.standing.update', $activeGrad), ['rank' => AlumniProfile::RANK_SENIOR])
            ->assertRedirect();

        $this->assertDatabaseHas('alumni_profiles', [
            'user_id' => $activeGrad->id,
            'rank' => AlumniProfile::RANK_SENIOR,
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $activeGrad->id,
            'type' => AlumniStandingPromoted::class,
        ]);

        // Demote back to junior works and clears promoted timestamp
        $this->actingAs($admin)
            ->patch(route('admin.alumni.standing.update', $activeGrad), ['rank' => AlumniProfile::RANK_JUNIOR])
            ->assertRedirect();

        $this->assertDatabaseHas('alumni_profiles', [
            'user_id' => $activeGrad->id,
            'rank' => AlumniProfile::RANK_JUNIOR,
            'rank_promoted_by_id' => null,
        ]);
    }

    public function test_historical_claim_page2_without_page1_does_not_flash_plaintext_password(): void
    {
        Storage::fake('local');

        $response = $this->post(route('alumni.claim.store'), [
            'first_name' => 'Legacy',
            'last_name' => 'Claimant',
            'email' => 'claim.nopassflash@example.test',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'birth_date' => '1990-05-10',
            'gender' => 'Female',
            'contact_number' => '09171234567',
            'street' => '14 Archive Street',
            'barangay' => 'Central',
            'city' => 'Iriga City',
            'province' => 'Camarines Sur',
            'region' => 'Bicol Region',
            'zip_code' => '4431',
            'educational_attainment' => 'High School Graduate',
            'school_name' => 'MCARE School',
            'education_year_graduated' => 2007,
            'training_completion_year' => 2018,
            'training_schedule' => 'AM',
            'evidence_type' => 'certificate',
            'evidence_document_page_2' => UploadedFile::fake()->create('page2.pdf', 50, 'application/pdf'),
            'privacy_consent' => '1',
        ]);

        $response->assertRedirect(route('alumni.claim.create'));
        $response->assertSessionHasErrors('evidence_document_page_2', errorBag: 'alumniClaim');
        $oldInput = session('_old_input', []);
        $this->assertArrayNotHasKey('password', $oldInput);
        $this->assertArrayNotHasKey('password_confirmation', $oldInput);
    }

    private function graduatedUser(string $contact, string $name = 'Graduated Caregiver', bool $archived = false): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role' => 'trainee',
            'contact_number' => $contact,
            'trainee_status' => $archived ? null : EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        $application = EnrollmentApplication::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'program' => 'Caregiving NC II',
            'first_name' => explode(' ', $name)[0],
            'last_name' => explode(' ', $name)[1] ?? 'User',
            'birth_date' => '1999-01-01',
            'gender' => 'Female',
            'contact_number' => $contact,
            'schedule_preference' => 'AM',
            'street' => '1 Street',
            'barangay' => 'Central',
            'city' => 'Iriga City',
            'province' => 'Camarines Sur',
            'zip_code' => '4431',
            'educational_attainment' => 'College Graduate',
            'school_name' => 'MCARE School',
            'year_graduated' => 2021,
            'status' => EnrollmentApplication::STATUS_APPROVED,
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        if ($archived) {
            $application->forceFill(['archived_at' => now()])->save();
        }

        return $user;
    }

    private function publishedOpportunity(User $admin, array $overrides = []): CareerOpportunity
    {
        return CareerOpportunity::create(array_merge([
            'created_by_id' => $admin->id,
            'title' => 'Private Home Caregiver, Iriga City',
            'estimated_salary' => 'PHP 18,000 / month',
            'estimated_start_date' => now()->addWeek()->toDateString(),
            'patient_gender' => CareerOpportunity::GENDER_FEMALE,
            'mobility_status' => CareerOpportunity::MOBILITY_AMBULATORY,
            'patient_age' => 74,
            'employer' => 'MCARE-Coordinated Placement',
            'description' => 'Privacy-minimal career posting.',
            'is_published' => true,
            'published_at' => now(),
            'sms_mode' => CareerOpportunity::SMS_NONE,
        ], $overrides));
    }
}
