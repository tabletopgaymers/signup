<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_calendar', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('event_calendar')->insert(['id' => 1]);

        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 150)->unique();
            $table->date('start_date');
            $table->date('stop_date');
            $table->string('timezone', 64);
            $table->dateTime('starts_at', 6);
            $table->dateTime('ends_at', 6);
            $table->boolean('giveaway_enabled')->default(false);
            $table->index(['starts_at', 'ends_at']);
        });

        Schema::table('registrations', function (Blueprint $table): void {
            $table->foreignId('referral_event_id')->nullable()->constrained('events')->restrictOnDelete();
            $table->foreignId('selected_event_id')->nullable()->constrained('events')->restrictOnDelete();
            $table->boolean('giveaway_answer')->nullable();
            $table->index('accepted_at');
            $table->index('email_key');
        });

        Schema::create('giveaway_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->foreignId('registration_id')->constrained()->restrictOnDelete();
            $table->dateTime('entered_at', 6);
            $table->boolean('retroactive');
            $table->unique(['event_id', 'registration_id']);
            $table->index(['event_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('giveaway_entries');
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('referral_event_id');
            $table->dropConstrainedForeignId('selected_event_id');
            $table->dropIndex(['accepted_at']);
            $table->dropIndex(['email_key']);
            $table->dropColumn('giveaway_answer');
        });
        Schema::dropIfExists('events');
        Schema::dropIfExists('event_calendar');
    }
};
