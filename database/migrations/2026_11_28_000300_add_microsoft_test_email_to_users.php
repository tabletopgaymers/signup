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
            $email = $table->string('microsoft_test_email', 254)->nullable()->unique();
            if (in_array(Schema::getConnection()->getDriverName(), ['mariadb', 'mysql'], true)) {
                $email->collation('utf8mb4_bin');
            }
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('microsoft_test_email')->exists()) {
            throw new RuntimeException('Retain the test identities and their role history before rolling back this migration.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['microsoft_test_email']);
            $table->dropColumn('microsoft_test_email');
        });
    }
};
