<?php

use App\Models\Package;
use Illuminate\Database\Migrations\Migration;

/**
 * The stored feature lists had drifted from what the pricing page advertises (Professional still said
 * "Manuals & Manual Updates, Safety Review..."). They now hold the services each package includes, lower tiers
 * included, as listed in config/package_features.php.
 */
return new class extends Migration
{
    private const FEATURES = [
        'essential' => [
            'Exclusions Screening',
            'Compliance Hotline',
            'Compliance & Ethics Program',
            'HIPAA Privacy & Security Policies',
            'Trainings',
        ],
        'professional' => [
            'Exclusions Screening',
            'Compliance Hotline',
            'Compliance & Ethics Program',
            'HIPAA Privacy & Security',
            'Trainings',
        ],
        'advanced' => [
            'Exclusions Screening',
            'Compliance Hotline',
            'Compliance & Ethics Program',
            'HIPAA Privacy & Security',
            'Trainings',
            'Coding & Documentation Mini Audit (10 encounters/provider)',
            'Security Risk Assessment (SRA)',
            'Guidance of Compliance Structure',
            'Periodic Compliance Meeting',
        ],
        'complete' => [
            'Exclusions Screening',
            'Compliance Hotline',
            'Compliance & Ethics Program',
            'HIPAA Privacy & Security',
            'Trainings',
            'Coding & Documentation Mini Audit (10 encounters/provider)',
            'Security Risk Assessment (SRA)',
            'Guidance of Compliance Structure',
            'Periodic Compliance Meeting',
            'Customized Compliance Program',
            'Compliance Officer Needs: Co-Sourced, Fractional, or Outsourced',
        ],
    ];

    public function up(): void
    {
        foreach (self::FEATURES as $slug => $features) {
            Package::where('slug', $slug)->update(['features' => $features]);
        }
    }

    public function down(): void
    {
        // The earlier wording is not kept: the lists are re-seeded by PackageSeeder.
    }
};
