<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * practices.tax_id is now stored encrypted (App\Casts\EncryptedWhenStored), and an encrypted value
 * is about 200 characters. Only the column length changes: no row is read or rewritten here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('practices', 'tax_id')) {
            Schema::table('practices', fn (Blueprint $table) => $table->string('tax_id', 255)->nullable()->change());
        }
    }

    public function down(): void
    {
        // Left at 255: shortening it would cut off encrypted values.
    }
};
