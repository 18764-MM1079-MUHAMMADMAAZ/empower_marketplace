<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profile details talkEHR / CareCloud now send on sign-in, shown on My Account: the user's middle
 * name, NPI and provider title, and the practice's type, Group NPI, Tax ID (EIN) and fax. The DBA
 * already has a column (dba_name). npi_number was dropped in 2026_09_23 and comes back here as the
 * practice's Group NPI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('middle_name', 100)->nullable()->after('name');
            $table->string('npi', 10)->nullable()->after('middle_name');
            $table->string('title', 100)->nullable()->after('npi');
        });

        Schema::table('practices', function (Blueprint $table) {
            $table->string('practice_type', 100)->nullable()->after('specialty');
            if (! Schema::hasColumn('practices', 'npi_number')) {
                $table->string('npi_number', 10)->nullable()->after('practice_type');
            }
            $table->string('tax_id', 20)->nullable()->after('practice_type');
            $table->string('fax', 30)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['middle_name', 'npi', 'title']);
        });

        Schema::table('practices', function (Blueprint $table) {
            $table->dropColumn(['practice_type', 'npi_number', 'tax_id', 'fax']);
        });
    }
};
