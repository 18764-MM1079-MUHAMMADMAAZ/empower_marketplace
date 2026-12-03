<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CloverPayAPI (clover-payments-plan.md): the card is saved at Clover as a customer; renewals,
 * trial conversion and plan changes charge that customer. clover_card_token stays for
 * subscriptions saved with the older Empower Payment API until their card is updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('clover_customer_id', 64)->nullable()->after('clover_card_token')->index();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['clover_customer_id']);
            $table->dropColumn('clover_customer_id');
        });
    }
};
