<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CareCloud (CCH) identifies a practice by a business entity (BE) in its own system. Stored as sent
 * at CCH sign-in so support and billing can look the same practice up on CCH's side. talkEHR
 * practices leave these empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->unsignedBigInteger('be_id')->nullable();
            $table->unsignedBigInteger('be_parent_id')->nullable();
            $table->boolean('be_is_child')->nullable();
            $table->boolean('be_has_child')->nullable();
            // CCH's practice_billing_address {address1, city, state, zip}: pre-fills the checkout billing address.
            $table->json('billing_address')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->dropColumn(['be_id', 'be_parent_id', 'be_is_child', 'be_has_child', 'billing_address']);
        });
    }
};
