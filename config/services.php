<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o'),
    ],

    'clover_mtbc' => [
        'base_url' => env('CLOVER_MTBC_BASE_URL'),
        'username' => env('CLOVER_MTBC_USERNAME'),
        'password' => env('CLOVER_MTBC_PASSWORD'),
        'business_name' => env('CLOVER_MTBC_BUSINESS_NAME', config('app.name')),
    ],

    // MTBC's CloverPayAPI (clover-payments-plan.md): the card is entered in Clover's own secure
    // fields (iframe SDK) and only a one-time token reaches us; save-card keeps it at Clover as a
    // customer for renewals and trials. Used once all of base_url, secret_key, username, password,
    // public_key and merchant_id are set; until then checkout keeps the older APIs below.
    'clover_pay' => [
        'base_url' => env('CLOVER_PAY_API_BASE_URL'),
        'secret_key' => env('CLOVER_PAY_API_SECRET_KEY'),
        'username' => env('CLOVER_PAY_API_USERNAME'),
        // The plain password MTBC issued; sent as its lowercase SHA-256 hex.
        'password' => env('CLOVER_PAY_API_PASSWORD'),
        'business_name' => env('CLOVER_PAY_BUSINESS_NAME'),
        'application_name' => env('CLOVER_PAY_APPLICATION_NAME', 'Empower Marketplace'),
        // Browser side: the SDK and the merchant's public (PAKMS) key. Never the private key.
        'sdk_url' => env('CLOVER_SDK_URL', 'https://checkout.sandbox.dev.clover.com/sdk.js'),
        'public_key' => env('CLOVER_PUBLIC_KEY'),
        'merchant_id' => env('CLOVER_MERCHANT_ID'),
    ],

    'empower_payment_api' => [
        'base_url' => env('EMPOWER_PAYMENT_API_BASE_URL'),
        'username' => env('EMPOWER_PAYMENT_API_USERNAME'),
        'password' => env('EMPOWER_PAYMENT_API_PASSWORD'),
        'aes_key' => env('EMPOWER_PAYMENT_API_AES_KEY'),
        // Create_Charge's body-level username/password are the same CLOVER_MTBC_* merchant
        // credentials already used for the existing single-payment flow (confirmed) — not the
        // auth-token credentials above (those are rejected here: "Invalid username or password").
        'charge_username' => env('EMPOWER_PAYMENT_API_CHARGE_USERNAME', env('CLOVER_MTBC_USERNAME')),
        'charge_password' => env('EMPOWER_PAYMENT_API_CHARGE_PASSWORD', env('CLOVER_MTBC_PASSWORD')),
        'business_name' => env('EMPOWER_PAYMENT_API_BUSINESS_NAME', env('CLOVER_MTBC_BUSINESS_NAME', config('app.name'))),
        'trial_reminder_days_before' => env('EMPOWER_PAYMENT_API_TRIAL_REMINDER_DAYS', 3),
    ],

    // MTBC's EmpowerSSOAPI — a single-endpoint credential-verification API for the "Sign in with
    // CareCloud"/"Sign in with talkEHR" login buttons (see sso.md §1a). Separate host and
    // credentials from empower_payment_api above; do not merge the two.
    // One login service per platform: talkEHR and CareCloud (CCH) are different platforms with their
    // own endpoints. A provider's sign-in button only appears once its base URL is configured.
    'empower_sso_api' => [
        'providers' => [
            'talkehr' => env('EMPOWER_SSO_API_BASE_URL'),
            // CareCloud: the full login URL (not a base), plus the shared AES-128 key for the password.
            'carecloud' => env('EMPOWER_SSO_CCH_LOGIN_URL'),
        ],
        'cch_aes_key' => env('EMPOWER_SSO_CCH_AES_KEY'),
        // talkEHR (EmpowerSSOAPI): Marketplace's own service login for POST /api/Auth/token, whose
        // JWT authorises /api/Auth/login (Bearer). Put the plain service password MTBC issued; it is
        // sent as its SHA-256 digest. Leave all three empty for the older API that needs no token.
        'talkehr_secret_key' => env('EMPOWER_SSO_API_SECRET_KEY'),
        'talkehr_client_username' => env('EMPOWER_SSO_API_CLIENT_USERNAME'),
        'talkehr_client_password' => env('EMPOWER_SSO_API_CLIENT_PASSWORD'),
    ],

    'carecloud' => [
        'msa_url' => env('CARECLOUD_MSA_URL', '#'),
    ],

    // Recipient for the daily Finance report (sso.md §10). Falls back to every Admin-role user
    // (SendFinanceDailyReport::recipients()) when unset, same as every other admin notification
    // in this app — set this only if Finance should get it instead of/in addition to that list.
    'finance' => [
        'report_email' => env('FINANCE_REPORT_EMAIL'),
        // Comma-separated addresses copied (Cc) on every Finance report, which carries every order form.
        'order_form_copy_emails' => env('FINANCE_ORDER_FORM_COPY_EMAILS'),
        // Orders created on or after this date must carry a recorded acceptance of the Terms & Conditions to get an order form; earlier ones print a line saying it was not recorded online.
        'acceptance_required_from' => env('ORDER_FORM_ACCEPTANCE_FROM', '2026-12-22'),
    ],

    // Empower LMS (Moodle). Course ids are the shared training courses every LMS-enabled client gets;
    // the state-specific course is added on top, chosen from the practice's state.
    'moodle' => [
        'base_url' => env('MOODLE_BASE_URL', 'https://education.empowerhci.com'),
        'token' => env('MOODLE_TOKEN'),
        'student_role_id' => env('MOODLE_STUDENT_ROLE_ID', 5),
        // Login method for provisioned accounts: IOMAD's OpenID Connect plugin (Marketplace single sign-on).
        'auth' => env('MOODLE_AUTH_PLUGIN', 'iomadoidc'),
        // MOODLE_STATE_COURSE_IDS overrides the map for an LMS whose ids differ, e.g. "TX:7,NC:8".
        'state_course_ids' => collect(explode(',', (string) env('MOODLE_STATE_COURSE_IDS', 'TX:7,NC:8,NY:9,IL:10,CO:11')))
            ->map(fn (string $pair) => explode(':', trim($pair)))
            ->filter(fn (array $pair) => count($pair) === 2 && $pair[0] !== '' && is_numeric($pair[1]))
            ->mapWithKeys(fn (array $pair) => [strtoupper($pair[0]) => (int) $pair[1]])
            ->all(),

        // Practice onboarding (v6, lms-practice-onboarding-plan.md): courses by role, not package.
        // Everyone: the 6 standard courses (C&E, Cybersecurity, Harassment Prevention, HIPAA
        // Privacy, HIPAA Security, OSHA) + the state course. Admin and Office Manager also get
        // 13, Role of Compliance Officer.
        // MOODLE_STANDARD_COURSE_IDS (comma-separated) overrides the list for an LMS whose ids differ.
        'standard_course_ids' => array_map('intval', array_filter(explode(',', (string) env('MOODLE_STANDARD_COURSE_IDS', '6,12,14,15,16,18')), 'strlen')),
        'role_course_ids' => [
            // MOODLE_COMPLIANCE_OFFICER_COURSE_ID overrides the id of "Role of Compliance Officer".
            'admin' => [(int) env('MOODLE_COMPLIANCE_OFFICER_COURSE_ID', 13)],
            'office_manager' => [(int) env('MOODLE_COMPLIANCE_OFFICER_COURSE_ID', 13)],
        ],
        // Language for new LMS users. Empty = the LMS default (en_us on live). The staging LMS
        // has no en_us language pack, so it needs MOODLE_USER_LANG=en.
        'user_lang' => env('MOODLE_USER_LANG'),
        // v6 SR-03: short name of the LMS user profile field that shows the role picked on the role
        // screen ("Practice role"). Empty = not sent. Create the field in Moodle first.
        'role_profile_field' => env('MOODLE_ROLE_PROFILE_FIELD'),
        // v6 open point: copy the practice's Office Managers on the admin invite (C4) and reminder.
        'invite_cc_office_managers' => (bool) env('LMS_INVITE_CC_OFFICE_MANAGERS', true),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
