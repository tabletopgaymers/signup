<?php

namespace Tests\Feature;

use App\Actions\DispatchWinnerNotifications;
use App\Actions\RunGiveawayDraw;
use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\GiveawayEntry;
use App\Models\Registration;
use App\Models\User;
use App\Services\MicrosoftGraphMail;
use App\Services\WinnerMail;
use App\Support\StageRehearsal;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class StageRehearsalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'stage');
        Http::preventStrayRequests();
        $this->travelTo(now('UTC')->setDate(2026, 12, 8)->setTime(17, 0));
        config([
            'stage-rehearsal.run' => 'a--b-',
            'stage-rehearsal.reservation' => 'fixture-reservation',
            'stage-rehearsal.capture_enabled' => false,
            'stage-rehearsal.capture_browser_attempts' => '',
            'winner-mail.transport' => 'disabled',
            'services.mailchimp.enabled' => false,
        ]);
    }

    public function test_fixture_target_requires_the_deploy_schema_on_the_configured_and_actual_writer(): void
    {
        $writer = Mockery::mock(Connection::class);
        $writer->shouldReceive('getDriverName')->times(3)->andReturn('mariadb');
        $writer->shouldReceive('getDatabaseName')->times(3)->andReturn('signup_stage', 'deploy_signup_stage', 'deploy_signup_stage');
        $writer->shouldReceive('selectOne')->twice()->with('select database() as active_schema', [], false)
            ->andReturn((object) ['active_schema' => 'signup_stage'], (object) ['active_schema' => 'deploy_signup_stage']);
        $original = DB::getFacadeRoot();
        try {
            DB::shouldReceive('connection')->times(3)->andReturn($writer);
            $verify = fn () => StageRehearsal::verifyFixtureTarget('deploy_signup_stage', 'a--b-', 'fixture-reservation');
            $this->assertThrows($verify, \RuntimeException::class, 'configured and connected Stage writer');
            $this->assertThrows($verify, \RuntimeException::class, 'configured and connected Stage writer');
            $verify();
        } finally {
            DB::swap($original);
        }
        $this->assertDatabaseEmpty('events');
        $this->assertDatabaseEmpty('registrations');
    }

    public function test_stage_loader_and_live_edit_refuse_outside_the_verified_cohort(): void
    {
        $arguments = ['profile' => 'stage', '--database' => 'deploy_signup_stage', '--run-tag' => 'a--b-', '--reservation' => 'wrong'];
        $this->artisan('readiness:fixtures', $arguments)->expectsOutputToContain('matching configured run and reservation')->assertFailed();
        $arguments['--reservation'] = 'fixture-reservation';
        foreach (['signup_stage', 'other_stage'] as $wrong) {
            $this->artisan('readiness:fixtures', ['--database' => $wrong, '--apply' => true] + $arguments)
                ->expectsOutputToContain('exact disposable schema')->assertFailed();
        }
        $this->assertDatabaseEmpty('events');
        $this->assertDatabaseEmpty('registrations');
        try {
            StageRehearsal::verifyFixtureTarget('deploy_signup_stage', 'a--b-', 'fixture-reservation');
            $this->fail('The Stage schema guard accepted SQLite.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('configured and connected Stage writer', $error->getMessage());
        }

        $event = $this->event(StageRehearsal::slug('main'), false);
        $this->assertSame('rehearsal-a--b--main', $event->slug);
        $wanted = $this->registration(StageRehearsal::fixtureEmail('legacy-setup'), StageRehearsal::attemptId('legacy-setup'));
        $foreign = $this->registration('existing@example.test', StageRehearsal::attemptId('legacy-overlap'));
        $tagOnly = $this->registration(StageRehearsal::fixtureEmail('selected-main'));
        $event = app(SaveEvent::class)->handle($event, $event->only(['name', 'start_date', 'stop_date', 'timezone']) + ['giveaway_enabled' => true]);

        $this->assertSame([$wanted->id], $event->giveawayEntries()->pluck('registration_id')->all());
        $this->assertFalse($foreign->giveawayEntries()->exists());
        $this->assertFalse($tagOnly->giveawayEntries()->exists());
    }

    public function test_capture_off_keeps_stage_draws_without_notifications_and_denies_graph(): void
    {
        config(['winner-mail.transport' => 'graph']);
        Mail::shouldReceive('build')->never();
        $this->assertFalse(WinnerMail::enabled());
        $mail = app(WinnerMail::class);
        $this->assertSame('failed', $mail->send('existing@example.test', 'Fixture', '<p>Fixture</p>', app(MicrosoftGraphMail::class))['outcome']);
        $old = $this->event('Old Stage giveaway', true);
        $this->entry($old, $this->registration('existing@example.test'));

        $input = $old->only(['name', 'start_date', 'stop_date', 'timezone']) + ['giveaway_enabled' => false];
        foreach ([null, $old] as $original) {
            try {
                app(SaveEvent::class)->handle($original, $input);
                $this->fail('An unrelated Stage event was written.');
            } catch (ValidationException $error) {
                $this->assertStringContainsString('Only events belonging', $error->errors()['name'][0]);
            }
        }
        $this->assertTrue($old->fresh()->giveaway_enabled);
        $otherRun = $this->event('Other Stage giveaway', true);
        $otherRun->update(['slug' => StageRehearsal::slug('other-main')]);
        $actor = User::factory()->create();
        $run = app(RunGiveawayDraw::class);
        $this->assertRefusedDraw(fn () => $run->handle($old, $actor, (string) Str::uuid(), 'final', 1), 'outside the current Stage rehearsal');
        $this->assertRefusedDraw(fn () => $run->handle($otherRun, $actor, (string) Str::uuid(), 'regular', 1), 'outside the current Stage rehearsal');
        $this->assertDatabaseEmpty('giveaway_draws');
        $this->assertNull($old->fresh()->final_draw_id);
        $owned = $this->event(StageRehearsal::slug('browser'), true);
        $this->entry($owned, $this->registration('browser-01@'.StageRehearsal::domain()));
        $this->assertSame(1, $run->handle($owned, $actor, (string) Str::uuid(), 'regular', 1)->winners()->count());
        config(['stage-rehearsal.run' => null]);
        $draw = $run->handle($old, $actor, (string) Str::uuid(), 'regular', 1);

        $this->assertSame(1, $draw->winners()->count());
        $this->assertDatabaseEmpty('winner_notifications');
        $this->assertDatabaseEmpty('jobs');
        Http::assertNothingSent();
    }

    public function test_capture_fences_event_candidates_enqueue_and_the_final_recipient(): void
    {
        $event = $this->event(StageRehearsal::slug('main'), true);
        $actor = User::factory()->create();
        $email = 'browser-36@'.StageRehearsal::domain();
        $attempts = array_map(fn (int $i) => sprintf('%02d=%s', $i, Str::uuid()), range(1, 36));
        $ledger = implode(',', $attempts);
        $registration = $this->registration($email, substr($attempts[35], 3));
        $this->entry($event, $registration);
        $foreign = $this->entry($event, $this->registration('outside@example.test'));
        config([
            'stage-rehearsal.capture_enabled' => true,
            'stage-rehearsal.capture_event_ids' => (string) ($event->id + 1),
            'winner-mail.transport' => 'smtp',
            'winner-mail.queue' => 'signup-stage-a--b-',
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => 'sqlite',
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.after_commit' => false,
            'mail.mailers.smtp' => [
                'transport' => 'smtp', 'scheme' => 'smtps', 'host' => 'smtp-testmail.tabletopgaymers.org',
                'port' => 1025, 'username' => 'synthetic', 'password' => 'synthetic', 'url' => null,
            ],
            'mail.from.address' => 'capture@example.test',
        ]);
        $this->assertFalse(WinnerMail::enabled(), 'An actual SQLite writer must be refused.');
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('getDatabaseName')->once()->andReturn('deploy_signup_stage');
        $connection->shouldReceive('selectOne')->once()->with('select database() as active_schema', [], false)
            ->andReturn((object) ['active_schema' => 'other_stage']);
        $this->assertFalse(app(StageRehearsal::class)->connectedStageWriter($connection));
        $this->partialMock(StageRehearsal::class)->shouldReceive('connectedStageWriter')->andReturn(true);
        $this->assertTrue(WinnerMail::enabled());
        foreach ([str_repeat('a', 32), 'invalid-preparation'] as $preparation) {
            config(['release.preparation_id' => $preparation]);
            $this->assertFalse(WinnerMail::enabled());
            $this->assertNull(StageRehearsal::run());
            $this->artisan('readiness:fixtures', [
                'profile' => 'stage', '--database' => 'deploy_signup_stage',
                '--run-tag' => 'a--b-', '--reservation' => 'fixture-reservation',
            ])->expectsOutputToContain('matching configured run and reservation')->assertFailed();
        }
        config(['release.preparation_id' => null]);
        config(['mail.mailers.smtp.verify_peer' => false]);
        $this->assertFalse(WinnerMail::enabled());
        config(['mail.mailers.smtp' => array_diff_key(config('mail.mailers.smtp'), ['verify_peer' => true])]);

        $draw = fn () => app(RunGiveawayDraw::class)->handle($event, $actor, (string) Str::uuid(), 'regular', 1,
            ['subject' => 'Capture', 'html' => '<p>Fixture</p>']);
        $this->assertRefusedDraw($draw, 'outside the verified Stage capture run');
        config(['stage-rehearsal.capture_event_ids' => (string) $event->id]);
        $this->assertRefusedDraw($draw, 'recipient outside this rehearsal run');
        foreach (['malformed', $ledger.',01='.Str::uuid(), implode(',', array_replace($attempts, [35 => '36='.substr($attempts[0], 3)]))] as $invalid) {
            config(['stage-rehearsal.capture_browser_attempts' => $invalid]);
            $this->assertFalse(WinnerMail::enabled());
        }
        config(['stage-rehearsal.capture_browser_attempts' => $ledger]);
        $this->assertRefusedDraw($draw, 'recipient outside this rehearsal run');
        $this->assertDatabaseEmpty('giveaway_draws');

        $foreign->delete();
        $draw = $draw();
        $notice = $draw->notifications()->sole();
        $winner = $draw->winners()->sole();
        $registration->update(['submission_attempt_id' => (string) Str::uuid()]);
        $dispatch = app(DispatchWinnerNotifications::class);
        $dispatch->enqueue($notice->id, initial: true);
        $this->assertDatabaseEmpty('jobs');

        $mailer = app(WinnerMail::class);
        $transport = Mockery::mock();
        $transport->shouldReceive('html')->once()->withArgs(function ($html, $callback) use ($email) {
            $message = Mockery::mock(Message::class);
            $message->shouldReceive('from')->once()->with('capture@example.test', config('mail.from.name'))->andReturnSelf();
            $message->shouldReceive('replyTo')->once()->with('capture@example.test')->andReturnSelf();
            $message->shouldReceive('to')->once()->with($email)->andReturnSelf();
            $message->shouldReceive('subject')->once()->with('Capture')->andReturnSelf();
            $callback($message);

            return $html === '<p>Fixture</p>';
        })->andReturn(Mockery::mock(SentMessage::class));
        Mail::shouldReceive('build')->once()->andReturn($transport);
        $this->assertSame('failed', $mailer->send($email, 'Capture', '<p>Fixture</p>', app(MicrosoftGraphMail::class), $winner)['outcome']);
        $registration->update(['submission_attempt_id' => substr($attempts[35], 3)]);
        $dispatch->initial($draw);
        $this->assertDatabaseHas('jobs', ['queue' => 'signup-stage-a--b-']);
        $job = Queue::connection('database')->pop('signup-stage-a--b-');
        $this->assertNotNull($job);
        $this->partialMock(StageRehearsal::class)->shouldReceive('connectedStageWriter')->andReturn(false);
        $job->fire();
        $this->assertTrue($job->isReleased());
        $this->assertSame(0, $notice->fresh()->attempts);
        $this->partialMock(StageRehearsal::class)->shouldReceive('connectedStageWriter')->andReturn(true);
        $this->travel(61)->seconds();
        $job = Queue::connection('database')->pop('signup-stage-a--b-');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertSame('accepted', $notice->fresh()->send_state);
        Http::assertNothingSent();
    }

    private function event(string $name, bool $enabled): Event
    {
        $date = now('UTC')->toDateString();
        // An unrelated existing Stage event may be present before the rehearsal is configured.
        $run = config('stage-rehearsal.run');
        config(['stage-rehearsal.run' => str_starts_with($name, 'rehearsal-') ? $run : null]);
        try {
            return app(SaveEvent::class)->handle(null, [
                'name' => $name, 'start_date' => $date, 'stop_date' => $date,
                'timezone' => 'UTC', 'giveaway_enabled' => $enabled,
            ]);
        } finally {
            config(['stage-rehearsal.run' => $run]);
        }
    }

    private function registration(string $email, ?string $attempt = null): Registration
    {
        return Registration::create([
            'first_name' => 'Stage', 'last_name' => 'Fixture', 'email' => $email, 'email_key' => Str::lower($email),
            'accepted_at' => now('UTC'), 'newsletter' => false, 'submission_attempt_id' => $attempt ?? (string) Str::uuid(),
        ]);
    }

    private function entry(Event $event, Registration $registration): GiveawayEntry
    {
        return $event->giveawayEntries()->create(['registration_id' => $registration->id, 'entered_at' => now('UTC'), 'retroactive' => false]);
    }

    private function assertRefusedDraw(callable $draw, string $message): void
    {
        try {
            $draw();
            $this->fail('The Stage draw should have been refused.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString($message, $error->errors()['kind'][0]);
        }
    }
}
