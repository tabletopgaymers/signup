<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['email']);
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
            $table->uuid('microsoft_tenant_id')->nullable();
            $table->uuid('microsoft_object_id')->nullable();
            $table->unique(['microsoft_tenant_id', 'microsoft_object_id']);
            $table->boolean('is_convention_manager')->default(false);
        });

        Schema::create('convention_manager_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('target_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('acting_user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('granted');
            $table->dateTime('changed_at', 6);
        });
    }

    public function down(): void
    {
        // Existing Microsoft identities may violate the starter's password and email constraints.
        if (DB::table('users')->whereNotNull('microsoft_tenant_id')->exists()
            || DB::table('users')->whereNull('password')->orWhereNull('email')->exists()
            || DB::table('users')->select('email')->groupBy('email')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Review the user records before restoring the starter constraints.');
        }

        Schema::dropIfExists('convention_manager_changes');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['microsoft_tenant_id', 'microsoft_object_id']);
            $table->dropColumn(['microsoft_tenant_id', 'microsoft_object_id', 'is_convention_manager']);
            $table->string('email')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();
            $table->unique('email');
        });
    }
};
