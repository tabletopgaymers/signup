<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A link can be withheld before any transport attempt exists.
        Schema::table('registration_messages', function (Blueprint $table): void {
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at', 6)->nullable();
        });

        Schema::table('registration_message_attempts', function (Blueprint $table): void {
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->string('resolution', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registration_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn('cancelled_at');
        });

        Schema::table('registration_message_attempts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['resolved_at', 'resolution']);
        });
    }
};
