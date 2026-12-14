<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_id')->unique()->constrained()->restrictOnDelete();
            $table->uuid('hero_request_id')->unique();
            $table->string('origin');
            $table->string('hero_target');
            $table->string('transport');
            $table->unsignedBigInteger('hero_event_id');
            $table->text('hero_payload');
            $table->unsignedBigInteger('giveaway_event_id')->nullable();
            $table->string('giveaway_event_name', 150)->nullable();
            $table->dateTime('settled_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_responses');
    }
};
