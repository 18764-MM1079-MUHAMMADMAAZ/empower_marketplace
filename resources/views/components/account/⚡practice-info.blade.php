<?php

use App\Support\DisplayFormat;
use Livewire\Component;

/**
 * My Account › Practice Information (v5): read-only, as shown in the compliance manuals. For
 * talkEHR / CareCloud practices it's synced from the partner on each sign-in, including practice
 * type, Group NPI, Tax ID, phone, email and plan; fields the partner doesn't send yet show "—"
 * (my-account-plan.md).
 */
new class extends Component {};
?>

@include('account._practice', ['user' => auth()->user()])
