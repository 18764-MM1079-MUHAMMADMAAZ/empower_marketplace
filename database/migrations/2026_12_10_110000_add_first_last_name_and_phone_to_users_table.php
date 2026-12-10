<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts & Users admin: first and last name and a phone number for each user. `name` stays as the
 * display name (and is kept in step with the two by the User model), so nothing that reads it changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 100)->nullable()->after('name');
            $table->string('last_name', 100)->nullable()->after('first_name');
            $table->string('phone', 30)->nullable()->after('email');
        });

        // The first word is the first name, the rest the last name ("Mary Jo Smith" -> Mary / Jo Smith).
        DB::table('users')->orderBy('id')->each(function ($user) {
            $parts = preg_split('/\s+/', trim((string) $user->name), 2);

            DB::table('users')->where('id', $user->id)->update([
                'first_name' => mb_substr($parts[0] ?? '', 0, 100),
                'last_name' => mb_substr($parts[1] ?? '', 0, 100),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['first_name', 'last_name', 'phone']);
        });
    }
};
