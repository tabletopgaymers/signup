<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_responses', function (Blueprint $table): void {
            // Null state keeps prior captures outside the worker's lifecycle.
            $table->string('hero_state')->nullable();
            $table->unsignedInteger('hero_attempts')->default(0);
            $table->dateTime('hero_deadline', 6)->nullable();
            $table->dateTime('hero_due_at', 6)->nullable();
            $table->dateTime('hero_claim_until', 6)->nullable();
            $table->string('hero_error')->nullable();
            $table->text('hero_result')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registration_responses', function (Blueprint $table): void {
            $table->dropColumn(['hero_state', 'hero_attempts', 'hero_deadline', 'hero_due_at',
                'hero_claim_until', 'hero_error', 'hero_result']);
        });
    }
};
