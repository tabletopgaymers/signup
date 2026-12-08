<?php

namespace Tests\Feature;

use App\Actions\RunGiveawayDraw;
use App\Actions\SaveEvent;
use App\Jobs\SendWinnerNotification;
use App\Models\Registration;
use App\Models\User;
use App\Support\ReadinessTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ReadinessFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_scenario_manifest_and_the_outside_target_guard(): void
    {
        Http::preventStrayRequests();
        $options = [
            'profile' => 'scenarios',
            '--anchor' => '2026-12-08T17:00:00Z',
            '--database' => 'signup_readiness_scenarios',
        ];
        $this->assertSame(0, Artisan::call('readiness:fixtures', $options));
        $manifest = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(25, $manifest['scenario_count']);
        $this->assertSame(16, $manifest['expected_main_entries_before_backfill']);
        $this->assertSame(14, $manifest['expected_main_unique_before_backfill']);
        $this->assertSame(['legacy-setup', 'selected-main'], $manifest['expected_main_backfill']);
        $this->assertDatabaseEmpty('registrations');

        $this->assertSame(1, Artisan::call('readiness:fixtures', ['--database' => 'signup_local'] + $options));
        $this->app->instance('env', 'local');
        $this->assertSame(1, Artisan::call('readiness:fixtures', $options + ['--apply' => true]));
        $this->assertStringContainsString('different server or schema', Artisan::output());
        $this->assertSame(1, Artisan::call('readiness:prepare-recovery', ['--database' => 'signup_readiness_volume', '--run-tag' => 'fixture-one']));
        $this->assertDatabaseEmpty('registrations');
        $this->assertDatabaseEmpty('events');
        $this->assertDatabaseEmpty('jobs');
        Http::assertNothingSent();
    }

    public function test_recovery_requires_a_quiet_schema_and_matches_the_actual_first_job(): void
    {
        Http::preventStrayRequests();
        config([
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => 'sqlite',
            'queue.connections.database.table' => 'other_jobs',
            'queue.connections.database.queue' => 'readiness-newsletter',
            'winner-mail.queue' => 'readiness-winners',
            'winner-mail.transport' => 'graph',
        ]);
        $this->assertGuardFails(fn () => ReadinessTarget::verifyWinnerQueue(), 'jobs table');
        config(['queue.connections.database.table' => 'jobs']);
        ReadinessTarget::verifyWinnerQueue();

        $day = now('UTC')->toDateString();
        $event = app(SaveEvent::class)->handle(null, [
            'name' => 'Readiness recovery', 'timezone' => 'UTC', 'start_date' => $day, 'stop_date' => $day, 'giveaway_enabled' => true,
        ]);
        $registration = Registration::create([
            'submission_attempt_id' => (string) Str::uuid(), 'first_name' => 'Synthetic', 'last_name' => 'Winner',
            'email' => ReadinessTarget::RECOVERY_RECIPIENT, 'email_key' => ReadinessTarget::RECOVERY_RECIPIENT,
            'accepted_at' => now('UTC'), 'newsletter' => false,
        ]);
        $event->giveawayEntries()->create(['registration_id' => $registration->id, 'entered_at' => now('UTC'), 'retroactive' => false]);
        $draw = app(RunGiveawayDraw::class)->handle($event, User::factory()->create(), (string) Str::uuid(), 'final', 1,
            ['subject' => 'Signup readiness probe-one', 'html' => '<p>Fixture</p>']);
        $notice = $draw->notifications()->sole();

        $this->assertDatabaseEmpty('jobs');
        $this->assertGuardFails(fn () => ReadinessTarget::verifyNoOtherWinnerWork(), 'existing winner work');
        $draw->update(['results_released_at' => now('UTC')]);
        $this->assertGuardFails(fn () => ReadinessTarget::verifyNoOtherWinnerWork(), 'existing winner work');
        $draw->update(['results_released_at' => null]);
        $this->travel(11)->seconds();
        $this->artisan('winners:recover')->assertSuccessful();
        $job = DB::table('jobs')->sole();
        $this->assertSame((int) $job->id, ReadinessTarget::verifiedRecoveryJob($notice->id, 'probe-one'));
        $this->assertGuardFails(fn () => ReadinessTarget::verifiedRecoveryJob($notice->id, 'another-tag'), 'does not match');

        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $payload['data']['command'] = serialize(new SendWinnerNotification($notice->id, 2));
        DB::table('jobs')->where('id', $job->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->assertGuardFails(fn () => ReadinessTarget::verifiedRecoveryJob($notice->id, 'probe-one'), 'first send attempt');
        Http::assertNothingSent();
    }

    private function assertGuardFails(callable $check, string $message): void
    {
        try {
            $check();
            $this->fail('Expected the rehearsal guard to reject this state.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }
}
