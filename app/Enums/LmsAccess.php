<?php

namespace App\Enums;

/** Extra LMS rights that need approval (v6 BR-04/BR-05). Training itself never does (BR-06). */
enum LmsAccess: string
{
    case Admin = 'admin';
    case Reports = 'reports';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Practice admin',
            self::Reports => 'Practice training reports',
        };
    }

    /** The IOMAD manager type granted on approval. */
    public function managerType(): int
    {
        return match ($this) {
            self::Admin => LmsRole::MANAGER_COMPANY,
            self::Reports => LmsRole::MANAGER_REPORTER,
        };
    }
}
