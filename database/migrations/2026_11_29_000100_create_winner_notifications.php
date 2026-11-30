<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('giveaway_draws', function (Blueprint $table): void {
            $table->string('message_subject', 200)->nullable();
            $table->text('message_html')->nullable();
            $table->dateTime('dispatch_deadline_at')->nullable();
            $table->dateTime('results_released_at')->nullable();
            $table->index(['results_released_at', 'dispatch_deadline_at'], 'draw_dispatch_due');
        });

        Schema::create('winner_message_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('subject', 200);
            $table->text('html');
            $table->foreignId('editor_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('winner_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('winner_id')->constrained('giveaway_winners')->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('request_key', 36);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('subject', 200)->nullable();
            $table->text('html')->nullable();
            $table->string('queue_outcome', 12)->nullable();
            $table->string('send_state', 12)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('queued_attempt')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('claim_expires_at')->nullable();
            $table->index(['send_state', 'queued_attempt', 'next_attempt_at'], 'winner_send_due');
            $table->index(['send_state', 'claim_expires_at'], 'winner_claim_due');
            $table->unique(['winner_id', 'request_key']);
        });

        Schema::create('winner_notification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notification_id')->constrained('winner_notifications')->restrictOnDelete();
            $table->unsignedTinyInteger('attempt_number');
            $table->dateTime('claimed_at');
            $table->dateTime('expires_at');
            $table->dateTime('finished_at')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->unsignedSmallInteger('provider_status')->nullable();
            $table->uuid('correlation_id')->nullable();
            $table->unique(['notification_id', 'attempt_number'], 'winner_send_attempt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('winner_notification_attempts');
        Schema::dropIfExists('winner_notifications');
        Schema::dropIfExists('winner_message_templates');

        Schema::table('giveaway_draws', function (Blueprint $table): void {
            $table->dropIndex('draw_dispatch_due');
            $table->dropColumn(['message_subject', 'message_html', 'dispatch_deadline_at', 'results_released_at']);
        });
    }
};
