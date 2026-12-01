<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per "finish signing up" reminder sent, so the daily run never sends one twice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signup_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The paid order whose intake isn't finished (intake stage only).
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('stage', 20);
            $table->unsignedTinyInteger('reminder_number');
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->index(['user_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signup_reminders');
    }
};
