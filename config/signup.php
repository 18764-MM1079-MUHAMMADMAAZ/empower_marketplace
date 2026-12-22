<?php

/*
| Who may sign up on the Marketplace through a partner sign-in (new accounts only; people who
| already have an account are not affected). Only the practice admin signs up: they then add
| their colleagues in the LMS. Kept here so the lists can be changed later without touching code.
|
| Roles are compared without regard to case or surrounding spaces and must otherwise match the
| partner's role names exactly. For talkEHR the user must also carry is_admin = true.
*/
return [
    'talkehr' => [
        // talkEHR practice ids that also accept "Other Staff".
        'wide_practice_ids' => ['100'],
        'roles' => ['Admin', 'Administrator', 'Provider', 'N.P/P.A', 'Office Manager'],
        'wide_roles' => ['Admin', 'Administrator', 'Provider', 'N.P/P.A', 'Office Manager', 'Other Staff'],
        'require_is_admin' => true,
    ],
    'cch' => [
        // CareCloud sends its roles in provider_role; Office Manager is its admin role. There is no is_admin.
        'roles' => ['Office Manager'],
        'require_is_admin' => false,
        // Only the first Office Manager of a practice signs up; everyone else is pointed to them.
        'one_per_practice' => true,
    ],
];
