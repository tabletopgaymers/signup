<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_responses', function (Blueprint $table): void {
            $table->foreignId('hero_retry_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('hero_retry_at', 6)->nullable();
            $table->string('hero_retry_outcome')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registration_responses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hero_retry_by');
            $table->dropColumn(['hero_retry_at', 'hero_retry_outcome']);
        });
    }
};
