<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $server = in_array(Schema::getConnection()->getDriverName(), ['mariadb', 'mysql'], true);
        Schema::table('registrations', function (Blueprint $table) use ($server): void {
            if ($server) {
                $table->binary('email_key', 1016)->change();
            }
            $table->unique(['id', 'email_key'], 'draw_registration_key');
        });
        Schema::table('giveaway_entries', function (Blueprint $table): void {
            $table->unique(['id', 'event_id', 'registration_id'], 'draw_entry_key');
        });
        Schema::create('giveaway_draws', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('event_name', 150);
            $table->foreignId('officer_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->char('fingerprint', 64);
            $table->enum('kind', ['regular', 'final', 'supplemental']);
            $table->dateTime('drawn_at', 6);
            $table->dateTime('window_starts_at', 6);
            $table->dateTime('window_ends_at', 6);
            $table->dateTime('cutoff_at', 6);
            $table->unsignedBigInteger('highest_entry_id');
            $table->unsignedInteger('requested_count');
            $table->unsignedBigInteger('available_count');
            $table->enum('outcome', ['completed', 'insufficient']);
            $table->unique(['id', 'event_id'], 'draw_event_key');
            $table->index(['event_id', 'id']);
        });
        Schema::create('giveaway_winners', function (Blueprint $table) use ($server): void {
            $table->id();
            $table->unsignedBigInteger('draw_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('registration_id');
            if ($server) {
                $table->binary('email_key', 1016);
            } else {
                $table->string('email_key', 254);
            }
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 254);
            $table->unique(['event_id', 'email_key'], 'winner_email_per_event');
            $table->foreign(['draw_id', 'event_id'], 'winner_draw')->references(['id', 'event_id'])->on('giveaway_draws')->restrictOnDelete();
            $table->foreign(['entry_id', 'event_id', 'registration_id'], 'winner_entry')->references(['id', 'event_id', 'registration_id'])->on('giveaway_entries')->restrictOnDelete();
            $table->foreign(['registration_id', 'email_key'], 'winner_registration')->references(['id', 'email_key'])->on('registrations')->restrictOnDelete();
        });
        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedBigInteger('final_draw_id')->nullable();
            $table->foreign(['final_draw_id', 'id'], 'event_final_draw')->references(['id', 'event_id'])->on('giveaway_draws')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropForeign('event_final_draw');
            $table->dropColumn('final_draw_id');
        });
        Schema::dropIfExists('giveaway_winners');
        Schema::dropIfExists('giveaway_draws');
        Schema::table('giveaway_entries', fn (Blueprint $table) => $table->dropUnique('draw_entry_key'));
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropUnique('draw_registration_key');
            if (in_array(Schema::getConnection()->getDriverName(), ['mariadb', 'mysql'], true)) {
                $table->string('email_key', 254)->collation('utf8mb4_bin')->change();
            }
        });
    }
};
