<?php

namespace App\Enums;

enum NotificationCategory: string
{
    case Admissions = 'admissions';
    case Classroom = 'classroom';
    case Credentials = 'credentials';
    case Careers = 'careers';
    case Operations = 'operations';

    public function label(): string
    {
        return match ($this) {
            self::Admissions => 'Admissions & Payments',
            self::Classroom => 'Classroom & LMS',
            self::Credentials => 'Credentials & Graduation',
            self::Careers => 'Career Hub',
            self::Operations => 'System & Operations',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Admissions => 'Admissions',
            self::Classroom => 'Classroom',
            self::Credentials => 'Credentials',
            self::Careers => 'Careers',
            self::Operations => 'System',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Admissions => 'clipboard-check',
            self::Classroom => 'book-open',
            self::Credentials => 'award',
            self::Careers => 'briefcase',
            self::Operations => 'shield-halved',
        };
    }

    /**
     * Relevant filter tabs for a given portal role.
     *
     * @return list<self>
     */
    public static function forRole(?string $role, bool $isGraduate = false): array
    {
        return match ($role) {
            'admin' => [
                self::Operations,
                self::Admissions,
                self::Classroom,
                self::Credentials,
                self::Careers,
            ],
            'trainer' => [
                self::Classroom,
                self::Credentials,
                self::Operations,
            ],
            'alumni' => [
                self::Careers,
                self::Credentials,
                self::Operations,
            ],
            'applicant' => [
                self::Admissions,
                self::Operations,
            ],
            default => $isGraduate
                ? [
                    self::Careers,
                    self::Credentials,
                    self::Classroom,
                    self::Admissions,
                    self::Operations,
                ]
                : [
                    self::Classroom,
                    self::Admissions,
                    self::Credentials,
                    self::Operations,
                ],
        };
    }
}
