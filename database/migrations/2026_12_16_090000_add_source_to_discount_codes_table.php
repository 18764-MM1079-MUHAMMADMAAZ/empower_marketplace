<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Discount codes are managed per domain (talkehr | cch | marketplace). Codes that existed before
     * this became Marketplace codes (the card-paying public checkout they were made for), and the
     * same code text may now exist once per domain.
     */
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table) {
            $table->string('source')->default('marketplace')->after('code');
        });

        Schema::table('discount_codes', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['code', 'source']);
        });
    }

    public function down(): void
    {
        Schema::table('discount_codes', function (Blueprint $table) {
            $table->dropUnique(['code', 'source']);
            $table->unique('code');
            $table->dropColumn('source');
        });
    }
};
