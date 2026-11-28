<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('submission_attempt_id')->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 254);
            $emailKey = $table->string('email_key', 254);
            if (in_array(Schema::getConnection()->getDriverName(), ['mariadb', 'mysql'], true)) {
                $emailKey->collation('utf8mb4_bin');
            }
            $table->boolean('newsletter');
            $table->boolean('referral_other')->nullable();
            $table->string('referral_other_detail', 200)->nullable();
            $table->string('source_key', 32)->nullable();
            $table->string('source_other_detail', 200)->nullable();
            $table->text('comments')->nullable();
            $table->dateTime('accepted_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrations');
    }
};
