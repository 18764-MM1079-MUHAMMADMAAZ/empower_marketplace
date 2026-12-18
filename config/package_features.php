<?php

/*
 * What each package includes, as advertised on the pricing page. The pricing cards and My Account › Plan both
 * read this, so a package can't list one set of services on the page where it is sold and another on the page
 * where it is held. "provides" is what Empower does; "second" is what the practice provides.
 * Tiers are cumulative: "Includes Essential, plus" means the plan holds everything listed on the tiers below it.
 */
return [
    'essential' => [
        'provides' => ['sublabel' => null, 'items' => ['Exclusions Screening', 'Compliance Hotline']],
        'second' => ['label' => 'You Provide', 'items' => ['Compliance & Ethics Program', 'HIPAA Privacy & Security Policies', 'Trainings†']],
    ],
    'professional' => [
        'provides' => ['sublabel' => 'Includes Essential, plus', 'items' => ['Exclusions Screening', 'Compliance Hotline', 'Compliance & Ethics Program', 'HIPAA Privacy & Security', 'Trainings']],
        'second' => null,
    ],
    'advanced' => [
        'provides' => ['sublabel' => 'Includes Professional, plus', 'items' => ['Coding & Documentation Mini Audit‡ (10 encounters/provider)', 'Security Risk Assessment (SRA)', 'Guidance of Compliance Structure', 'Periodic Compliance Meeting']],
        'second' => ['label' => 'You Provide', 'items' => ['Your employee manual']],
    ],
    'complete' => [
        'provides' => ['sublabel' => 'Includes Advanced, plus', 'items' => ['Customized Compliance Program', 'Compliance Officer Needs: Co-Sourced, Fractional, or Outsourced']],
        'second' => null,
    ],
];
