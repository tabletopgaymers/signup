<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dateTime('retired_at', 6)->nullable();
        });

        Schema::table('registrations', fn (Blueprint $table) => $table->char('newsletter_target_key', 64)->nullable());
        Schema::table('winner_notifications', fn (Blueprint $table) => $table->dateTime('retirement_settled_at', 6)->nullable());

        Schema::create('retention_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('operation', 20);
            $table->unsignedBigInteger('notification_id')->nullable();
            $table->json('record_counts');
            $table->dateTime('occurred_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_audits');
        Schema::table('winner_notifications', fn (Blueprint $table) => $table->dropColumn('retirement_settled_at'));
        Schema::table('registrations', fn (Blueprint $table) => $table->dropColumn('newsletter_target_key'));
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('retired_at'));
    }
};
