<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->boolean('confirmation_requested')->default(false);
        });

        Schema::create('newsletter_syncs', function (Blueprint $table): void {
            $table->id();
            if (in_array(Schema::getConnection()->getDriverName(), ['mariadb', 'mysql'], true)) {
                $table->binary('email_key', 1016);
            } else {
                $table->string('email_key', 254);
            }
            $table->char('target_key', 64);
            $table->unique(['target_key', 'email_key']);
            $table->foreignId('latest_registration_id')->constrained('registrations')->restrictOnDelete();
            $table->foreignId('handled_registration_id')->nullable()->constrained('registrations')->restrictOnDelete();
            $table->string('state', 12)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->dateTime('dispatch_after', 6)->nullable();
            $table->uuid('claim_token')->nullable();
            $table->dateTime('claim_until', 6)->nullable();
            $table->string('outcome', 40)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->index(['state', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_syncs');
        Schema::table('registrations', fn (Blueprint $table) => $table->dropColumn('confirmation_requested'));
    }
};
