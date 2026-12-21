<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set when a renewal charge was sent and the payment processor never answered: the card may
     * have been charged, so the order is skipped by the billing run until someone has checked it.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('renewal_hold_at')->nullable()->after('last_renewal_error');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('renewal_hold_at');
        });
    }
};
