<?php

namespace App\Services;

/** Normalizes MTBC's EmpowerSSOAPI login response into one simple result. */
class EmpowerSsoLoginResult
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $declineMessage = null,
        public readonly ?string $externalUserId = null,
        public readonly ?string $email = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $practiceName = null,
        public readonly ?string $practiceAddress = null,
        public readonly ?string $practiceCity = null,
        public readonly ?string $practiceState = null,
        public readonly ?string $practiceZip = null,
        public readonly ?string $practicePhone = null,
        public readonly bool $isPracticeAdmin = false,
        /** @var array<int, array{id: string, name: string, user_name?: string}> */
        public readonly array $practices = [],
        public readonly ?string $selectedPracticeId = null,
        /** @var array<int, array{user_name?: string, first_name?: string, last_name?: string, email?: string}> */
        public readonly array $practiceAdmins = [],
        public readonly ?string $specialization = null,
        public readonly ?bool $accountStatus = null,
        public readonly ?string $subscriptionAccountId = null,
        public readonly ?string $preferredBillingOption = null,
        public readonly ?string $middleName = null,
        /** The user's own (individual) NPI: 10 digits, or null when the partner sent none or junk. */
        public readonly ?string $npi = null,
        /** The provider title from the partner's provider record, e.g. "MD". */
        public readonly ?string $title = null,
        public readonly ?string $practiceFax = null,
        public readonly ?string $practiceDba = null,
        public readonly ?string $practiceType = null,
        /** The practice's Group NPI: 10 digits, or null. */
        public readonly ?string $practiceGroupNpi = null,
        public readonly ?string $practiceTaxId = null,
        public readonly ?string $practiceEmail = null,
        public readonly ?string $practicePlanDescription = null,
        public readonly ?int $practiceBillableProviderCount = null,
        /** CareCloud only: the practice's business entity (BE) ID, its parent entity (7 = CareCloud) and whether it is a child / has children. */
        public readonly ?int $beId = null,
        public readonly ?int $beParentId = null,
        public readonly ?bool $beIsChild = null,
        public readonly ?bool $beHasChild = null,
        /** CareCloud only: the practice's billing address as {address1, city, state, zip}, or null when none was sent. */
        public readonly ?array $practiceBillingAddress = null,
        /** talkEHR only: the provider code from the sign-in response. */
        public readonly ?string $practiceProviderCode = null,
        /** The user's role at the practice, exactly as the partner names it. */
        public readonly ?string $role = null,
        /** The partner's is_admin flag: null when it was not sent (or not a clear yes/no). */
        public readonly ?bool $isAdmin = null,
    ) {}
}
