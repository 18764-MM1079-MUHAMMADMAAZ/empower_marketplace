<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who accepted the Terms & Conditions for an order, as they were at that moment (the name or title
 * on the user can change later), and the device they used. The device is kept as evidence and is
 * not printed on the order form; the IP address is already on the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('terms_accepted_by_name', 150)->nullable()->after('terms_accepted_ip');
            $table->string('terms_accepted_by_title', 100)->nullable()->after('terms_accepted_by_name');
            $table->string('terms_accepted_by_email')->nullable()->after('terms_accepted_by_title');
            $table->string('terms_accepted_user_agent')->nullable()->after('terms_accepted_by_email');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['terms_accepted_by_name', 'terms_accepted_by_title', 'terms_accepted_by_email', 'terms_accepted_user_agent']);
        });
    }
};
