<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Who to ask for and when to call. Empty on requests made before the form asked. */
    public function up(): void
    {
        Schema::table('specialist_call_requests', function (Blueprint $table) {
            $table->string('first_name', 100)->nullable()->after('order_id');
            $table->string('last_name', 100)->nullable()->after('first_name');
            $table->date('call_date')->nullable()->after('phone');
            $table->string('call_slot', 20)->nullable()->after('call_date');
            $table->date('second_call_date')->nullable()->after('call_slot');
            $table->string('second_call_slot', 20)->nullable()->after('second_call_date');
        });
    }

    public function down(): void
    {
        Schema::table('specialist_call_requests', function (Blueprint $table) {
            $table->dropColumn(['first_name', 'last_name', 'call_date', 'call_slot', 'second_call_date', 'second_call_slot']);
        });
    }
};
