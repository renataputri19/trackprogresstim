<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who has filled in the survey — never what they answered.
        Schema::create('sbo_participants', function (Blueprint $table) {
            $table->id();
            $table->string('edition', 20);
            $table->string('name');
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');

            // One submission per employee, per edition.
            $table->unique(['edition', 'name'], 'sbo_participants_unique');
        });

        // The answers — anonymous on purpose. Do NOT add a user, a name, a
        // timestamp or an auto-increment id: any of them would let a row be
        // matched with sbo_participants.
        Schema::create('sbo_responses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('edition', 20);
            $table->json('answers');
            // Counted on the dashboard yet? Flipped for a whole batch at once.
            $table->boolean('released')->default(false);

            $table->index(['edition', 'released']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sbo_responses');
        Schema::dropIfExists('sbo_participants');
    }
};
