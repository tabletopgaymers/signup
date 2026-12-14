<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_responses', function (Blueprint $table): void {
            $table->string('newsletter_status', 24)->nullable();
            $table->string('newsletter_outcome', 24)->nullable();
        });
        Schema::table('newsletter_syncs', function (Blueprint $table): void {
            $table->string('origin')->nullable();
            $table->boolean('response_mode')->default(false);
            $table->boolean('write_uncertain')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('newsletter_syncs', function (Blueprint $table): void {
            $table->dropColumn(['origin', 'response_mode', 'write_uncertain']);
        });
        Schema::table('registration_responses', function (Blueprint $table): void {
            $table->dropColumn(['newsletter_status', 'newsletter_outcome']);
        });
    }
};
