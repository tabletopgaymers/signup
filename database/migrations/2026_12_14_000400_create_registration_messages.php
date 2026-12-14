<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('response_id')->constrained('registration_responses')->restrictOnDelete();
            $table->string('kind', 16);
            $table->unique(['response_id', 'kind']);
            $table->string('state', 16)->default('waiting');
            $table->boolean('fallback')->default(false);
            $table->dateTime('due_at', 6)->nullable();
            $table->dateTime('claim_until', 6)->nullable();
            $table->unsignedInteger('checks')->default(0);
            $table->dateTime('check_after', 6)->nullable();
            $table->boolean('link_held')->default(false);
            $table->dateTime('accepted_at', 6)->nullable();
        });

        Schema::create('registration_message_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('registration_messages')->restrictOnDelete();
            $table->uuid('correlation_id')->unique();
            $table->dateTime('started_at', 6);
            $table->string('outcome', 16);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_message_attempts');
        Schema::dropIfExists('registration_messages');
    }
};
