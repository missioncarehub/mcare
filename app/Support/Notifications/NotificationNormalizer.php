<?php

namespace App\Support\Notifications;

use App\Enums\NotificationCategory;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Notifications\AdminOperationsNotification;
use App\Notifications\ApplicantDocumentOtpNotification;
use App\Notifications\CareerApplicationDecided;
use App\Notifications\CareerAwarded;
use App\Notifications\CareerOpportunityPublished;
use App\Notifications\ClassroomCommentPosted;
use App\Notifications\EnrollmentDocumentsReviseRequestedNotification;
use App\Notifications\EnrollmentStatusUpdatedNotification;
use App\Notifications\EnrollmentSubmittedNotification;
use App\Notifications\HistoricalAlumniClaimStatusUpdated;
use App\Notifications\LmsAnnouncementPublished;
use App\Notifications\LmsModulePublished;
use App\Notifications\LmsQuizPublished;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PaymentVerifiedNotification;
use App\Notifications\ReplacementDocumentSubmittedNotification;
use App\Notifications\TrainerModuleAssignedByAdmin;
use App\Support\AccountPortal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;

final class NotificationNormalizer
{
    /**
     * Map legacy v1 notification classes (without data.category) to canonical categories.
     *
     * @return array<class-string, NotificationCategory>
     */
    public static function legacyClassCategoryMap(): array
    {
        return [
            ApplicantDocumentOtpNotification::class => NotificationCategory::Admissions,
            EnrollmentSubmittedNotification::class => NotificationCategory::Admissions,
            EnrollmentDocumentsReviseRequestedNotification::class => NotificationCategory::Admissions,
            ReplacementDocumentSubmittedNotification::class => NotificationCategory::Admissions,
            PaymentVerifiedNotification::class => NotificationCategory::Admissions,
            EnrollmentStatusUpdatedNotification::class => NotificationCategory::Admissions,
            LmsModulePublished::class => NotificationCategory::Classroom,
            LmsQuizPublished::class => NotificationCategory::Classroom,
            LmsAnnouncementPublished::class => NotificationCategory::Classroom,
            AdminAnnouncementNotification::class => NotificationCategory::Classroom,
            ClassroomCommentPosted::class => NotificationCategory::Classroom,
            TrainerModuleAssignedByAdmin::class => NotificationCategory::Classroom,
            CareerOpportunityPublished::class => NotificationCategory::Careers,
            CareerApplicationDecided::class => NotificationCategory::Careers,
            CareerAwarded::class => NotificationCategory::Careers,
            HistoricalAlumniClaimStatusUpdated::class => NotificationCategory::Careers,
            AdminOperationsNotification::class => NotificationCategory::Operations,
            PasswordChangedNotification::class => NotificationCategory::Operations,
        ];
    }

    /**
     * Normalize a DatabaseNotification (v1 or v2) into a consistent view dictionary.
     *
     * @return array{
     *     id: string,
     *     category: NotificationCategory,
     *     category_label: string,
     *     priority: string,
     *     title: string,
     *     message: string,
     *     url: string,
     *     action_label: string,
     *     icon: string,
     *     occurrences: int,
     *     is_unread: bool,
     *     created_human: string,
     *     created_exact: string
     * }
     */
    public static function present(DatabaseNotification $notification, ?User $viewer = null): array
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $category = self::resolveCategory($notification->type, $data);
        $occurrences = max(1, (int) ($data['occurrences'] ?? 1));

        return [
            'id' => (string) $notification->getKey(),
            'category' => $category,
            'category_label' => $category->shortLabel(),
            'priority' => in_array($data['priority'] ?? null, ['normal', 'high', 'urgent'], true)
                ? (string) $data['priority']
                : 'normal',
            'title' => (string) ($data['title'] ?? 'MCARE update'),
            'message' => (string) ($data['message'] ?? 'Open the linked workspace for more details.'),
            'url' => self::safeRedirectUrl($data['url'] ?? null, $viewer),
            'action_label' => filled($data['action_label'] ?? null) ? (string) $data['action_label'] : 'Open',
            'icon' => filled($data['icon'] ?? null) ? (string) $data['icon'] : $category->icon(),
            'occurrences' => $occurrences,
            'is_unread' => $notification->read_at === null,
            'created_human' => $notification->created_at?->diffForHumans() ?? 'Recently',
            'created_exact' => $notification->created_at?->format('M d, Y g:i A') ?? 'Recently',
        ];
    }

    /**
     * Resolve the exact NotificationCategory for both v2 payloads and legacy v1 rows
     * (including AdminOperationsNotification domain events and URL fallbacks).
     *
     * @param  array<string, mixed>  $data
     */
    public static function resolveCategory(string $type, array $data = []): NotificationCategory
    {
        $explicit = isset($data['category']) && is_string($data['category'])
            ? NotificationCategory::tryFrom($data['category'])
            : null;

        // Specific non-operations categories on v2 payloads are authoritative immediately.
        if ($explicit !== null && ($explicit !== NotificationCategory::Operations || $type !== AdminOperationsNotification::class)) {
            return $explicit;
        }

        if ($type === AdminAnnouncementNotification::class && ($data['kind'] ?? null) === 'reminder') {
            return NotificationCategory::Admissions;
        }

        $event = strtolower(trim((string) ($data['event'] ?? '')));
        if ($event !== '') {
            if (str_starts_with($event, 'admission.')
                || str_starts_with($event, 'enrollment.')
                || str_starts_with($event, 'payment.')
                || str_starts_with($event, 'application.')) {
                return NotificationCategory::Admissions;
            }

            if (str_starts_with($event, 'career.')
                || str_starts_with($event, 'alumni.')
                || str_starts_with($event, 'historical-alumni.')
                || str_starts_with($event, 'historical_alumni.')) {
                return NotificationCategory::Careers;
            }

            if (str_starts_with($event, 'credential.')
                || str_starts_with($event, 'graduation.')
                || str_starts_with($event, 'learning.')
                || str_starts_with($event, 'cotc.')
                || str_starts_with($event, 'tor.')
                || str_starts_with($event, 'official-document.')) {
                return NotificationCategory::Credentials;
            }

            if (str_starts_with($event, 'lms.')
                || str_starts_with($event, 'classroom.')
                || str_starts_with($event, 'module.')
                || str_starts_with($event, 'quiz.')
                || str_starts_with($event, 'trainer.')
                || str_starts_with($event, 'attendance.')) {
                return NotificationCategory::Classroom;
            }
        }

        if ($type === AdminOperationsNotification::class) {
            $url = strtolower((string) ($data['url'] ?? ''));
            if ($url !== '') {
                if (str_contains($url, '/admin/applications')
                    || str_contains($url, '/admin/enrollments')
                    || str_contains($url, '/admin/payments')
                    || str_contains($url, '/applications/status')) {
                    return NotificationCategory::Admissions;
                }

                if (str_contains($url, '/alumni-jobs')
                    || str_contains($url, '/historical-alumni')
                    || str_contains($url, '/career-hub')) {
                    return NotificationCategory::Careers;
                }

                if (str_contains($url, '/document-studio')
                    || str_contains($url, '/official-documents')
                    || str_contains($url, '/documents/cotc')) {
                    return NotificationCategory::Credentials;
                }

                if (str_contains($url, '/learning/modules')
                    || str_contains($url, '/learning/quizzes')
                    || str_contains($url, '/classroom-comments')) {
                    return NotificationCategory::Classroom;
                }
            }
        }

        if ($explicit !== null) {
            return $explicit;
        }

        return self::legacyClassCategoryMap()[$type] ?? NotificationCategory::Operations;
    }

    /**
     * Scope a notifications query to a specific category in an engine-agnostic way
     * (avoiding MariaDB vs MySQL json_extract quoted-path incompatibilities on TEXT columns
     * and guaranteeing 100% parity with resolveCategory()).
     */
    public static function applyCategoryScope(Builder|MorphMany $query, NotificationCategory $category): Builder|MorphMany
    {
        $matchingIds = (clone $query)
            ->select(['id', 'type', 'data'])
            ->get()
            ->filter(function (DatabaseNotification $notification) use ($category): bool {
                $data = is_array($notification->data) ? $notification->data : [];

                return self::resolveCategory($notification->type, $data) === $category;
            })
            ->pluck('id')
            ->all();

        if ($matchingIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $matchingIds);
    }

    /**
     * Ensure click-through redirects only target internal paths or trusted MCARE origins.
     */
    public static function safeRedirectUrl(?string $rawUrl, ?User $viewer = null): string
    {
        $fallback = $viewer ? AccountPortal::urlFor($viewer) : route('landing');

        if (! is_string($rawUrl) || trim($rawUrl) === '') {
            return $fallback;
        }

        $trimmed = trim($rawUrl);

        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return $fallback;
        }

        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        $allowedHosts = array_filter([
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            app()->runningInConsole() ? null : strtolower((string) request()?->getHost()),
        ]);

        if ($host !== '' && in_array($host, $allowedHosts, true)) {
            return $trimmed;
        }

        return $fallback;
    }
}
