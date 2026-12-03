<?php

namespace App\Enums;

/** The role a user picks on their first Empower LMS screen (v6 BR-03, section 4). */
enum LmsRole: string
{
    case Admin = 'admin';
    case Provider = 'provider';
    case Np = 'np';
    case OfficeManager = 'office_manager';

    /** IOMAD manager types (local/iomad/lib/company.php get_managertypes()). */
    public const MANAGER_USER = 0;

    public const MANAGER_COMPANY = 1;

    public const MANAGER_REPORTER = 4;

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Provider => 'Provider',
            self::Np => 'NP',
            self::OfficeManager => 'Office Manager',
        };
    }

    /** What the role gives in the LMS, as shown on the role screen. */
    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Add people, assign courses, see reports and approve requests.',
            self::Provider, self::Np => 'Own training and certificates.',
            self::OfficeManager => 'Own training, plus training reports for the whole practice.',
        };
    }

    /** The extra right this role asks for beyond training, if any (BR-05). */
    public function extraAccess(): ?LmsAccess
    {
        return match ($this) {
            self::Admin => LmsAccess::Admin,
            self::OfficeManager => LmsAccess::Reports,
            default => null,
        };
    }

    /** Courses added for this role on top of the standard ones (services.moodle.role_course_ids).
     *  @return array<int, int> */
    public function courseIds(): array
    {
        return array_values(array_map('intval', config('services.moodle.role_course_ids.'.$this->value, [])));
    }
}
