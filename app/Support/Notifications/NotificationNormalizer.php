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
     * @param  array<string, mixed>  $data
     */
    public static function resolveCategory(string $type, array $data = []): NotificationCategory
    {
        if (isset($data['category']) && is_string($data['category'])) {
            $parsed = NotificationCategory::tryFrom($data['category']);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if ($type === AdminAnnouncementNotification::class && ($data['kind'] ?? null) === 'reminder') {
            return NotificationCategory::Admissions;
        }

        if ($type === AdminOperationsNotification::class && isset($data['event']) && is_string($data['event'])) {
            $event = strtolower($data['event']);
            if (str_starts_with($event, 'admission.') || str_starts_with($event, 'enrollment.') || str_starts_with($event, 'payment.')) {
                return NotificationCategory::Admissions;
            }
            if (str_starts_with($event, 'career.') || str_starts_with($event, 'alumni.')) {
                return NotificationCategory::Careers;
            }
            if (str_starts_with($event, 'credential.') || str_starts_with($event, 'graduation.')) {
                return NotificationCategory::Credentials;
            }
        }

        return self::legacyClassCategoryMap()[$type] ?? NotificationCategory::Operations;
    }

    /**
     * Scope a notifications query to a specific category (compatible with both v2 JSON and legacy v1 rows).
     */
    public static function applyCategoryScope(Builder|MorphMany $query, NotificationCategory $category): Builder|MorphMany
    {
        $legacyTypes = [];
        foreach (self::legacyClassCategoryMap() as $class => $mapped) {
            if ($mapped === $category && $class !== AdminAnnouncementNotification::class) {
                $legacyTypes[] = $class;
            }
        }

        return $query->where(function ($sub) use ($category, $legacyTypes): void {
            $sub->where('data->category', $category->value);

            if ($legacyTypes !== []) {
                $sub->orWhere(function ($legacy) use ($legacyTypes): void {
                    $legacy->whereNull('data->category')
                        ->whereIn('type', $legacyTypes);
                });
            }

            if ($category === NotificationCategory::Admissions) {
                $sub->orWhere(function ($legacyReminder): void {
                    $legacyReminder->whereNull('data->category')
                        ->where('type', AdminAnnouncementNotification::class)
                        ->where('data->kind', 'reminder');
                });
            }

            if ($category === NotificationCategory::Classroom) {
                $sub->orWhere(function ($legacyAnnouncement): void {
                    $legacyAnnouncement->whereNull('data->category')
                        ->where('type', AdminAnnouncementNotification::class)
                        ->where(function ($kindSub): void {
                            $kindSub->whereNull('data->kind')
                                ->orWhere('data->kind', '!=', 'reminder');
                        });
                });
            }
        });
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
