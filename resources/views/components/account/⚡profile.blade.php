<?php

use Livewire\Component;

/**
 * My Account › My Profile (v5). Read-only: partner (talkEHR / CareCloud) users' details come from
 * the partner. Fields the partner doesn't send yet (credentials, role, NPI, phone) show "—" until
 * they do (my-account-plan.md, "Data needed from talkEHR"). User type is set by Empower admins.
 */
new class extends Component {};
?>

@include('account._profile', ['user' => auth()->user()])
