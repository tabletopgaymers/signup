<?php

namespace Tests\Feature;

use App\Actions\SubmitRegistration;
use App\Jobs\ResolveHeroRegistration;
use App\Models\RegistrationResponse;
use App\Models\User;
use App\Services\HeroClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class HeroWorkTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://tg-hero.test/api/v1/ribbon-registrations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->startOfSecond());
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://tg-signup.test',
            'services.turnstile.test_mode' => true,
            'services.hero' => [
                'enabled' => true, 'base_url' => RegistrationResponse::LOCAL_HERO, 'api_key' => 'synthetic',
                'capture_enabled' => false, 'work_enabled' => true,
            ],
            'services.registration_mail.transport' => 'smtp',
            'services.mailchimp.enabled' => false,
            'queue.default' => 'sync', 'queue.connections.database.after_commit' => true,
        ]);
    }

    private function submit(string $email = 'river@example.test', bool $newsletter = false): RegistrationResponse
    {
        return app(SubmitRegistration::class)->handle((string) Str::uuid(), [
            'email' => $email, 'first_name' => 'River', 'last_name' => 'Example', 'newsletter' => $newsletter,
        ])->response;
    }

    private function runNext(): void
    {
        $job = Queue::connection('database')->pop('registration-responses');
        $this->assertNotNull($job);
        $job->fire();
    }

    public function test_dispatch_is_atomic_and_independent_of_newsletter(): void
    {
        DB::unprepared("CREATE TEMP TRIGGER reject_hero BEFORE INSERT ON jobs WHEN NEW.queue = 'registration-responses'
            BEGIN SELECT RAISE(ABORT, 'synthetic outage'); END");
        try {
            $this->submit();
            $this->fail('Expected a queue failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('synthetic outage', $error->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER reject_hero');
        }
        $this->assertDatabaseEmpty('registrations');
        $this->assertDatabaseEmpty('registration_responses');
        config(['services.mailchimp.enabled' => true, 'services.mailchimp.server_prefix' => 'us1',
            'services.mailchimp.audience_id' => 'testid', 'services.mailchimp.audience_name' => 'Test']);
        $work = $this->submit(newsletter: true);
        $this->assertDatabaseCount('newsletter_syncs', 1);
        $this->assertDatabaseCount('jobs', 2);
        $payload = DB::table('jobs')->where('queue', 'registration-responses')->sole()->payload;
        $this->assertStringNotContainsString('river@example.test', $payload);
        $this->assertStringNotContainsString($work->hero_request_id, $payload);
        Http::assertNothingSent();
    }

    public function test_oldest_by_microsecond_replays_then_wakes_waiting_successor(): void
    {
        $this->travel(2)->microseconds();
        $later = $this->submit('River@example.test');
        $this->travel(-1)->microseconds();
        $first = $this->submit();
        $this->travel(1)->seconds();
        $url = RegistrationResponse::LOCAL_HERO.'/invitations/'.Str::uuid();
        $reply = ['hero_status' => 'invitation_ready', 'xp_status' => 'recorded',
            'next_step_url' => $url, 'next_step_expires_at' => now()->addDay()->toISOString()];
        $headers = ['Cache-Control' => 'no-store'];
        Http::fake([self::URL => Http::sequence()->pushResponse(Http::failedConnection())
            ->push($reply, 200, $headers + ['TG-Request-Id' => $first->hero_request_id])
            ->push(['xp_status' => 'already_recorded'] + $reply, 200, $headers + ['TG-Request-Id' => $later->hero_request_id])]);
        $this->runNext();
        $this->assertSame('waiting', $later->refresh()->hero_state);
        Http::assertNothingSent();
        $this->runNext();
        $this->assertEquals(now()->addSeconds(15), $first->refresh()->hero_due_at);
        $this->travel(16)->seconds();
        $this->runNext();
        $this->assertSame('complete', $first->refresh()->hero_state);
        $this->assertSame($reply, $first->hero_result);
        $this->assertStringNotContainsString($url, $first->getRawOriginal('hero_result'));
        $this->assertNull($first->settled_at);
        $this->runNext();
        $this->assertSame('already_recorded', $later->refresh()->hero_result['xp_status']);
        Http::assertSentInOrder(array_map(fn ($item) => fn (Request $request) =>
            $request->hasHeader('TG-Request-Id', $item->hero_request_id) && $request->data() === $item->hero_payload,
            [$first, $first, $later]));
    }

    public function test_backoff_and_provider_delay_never_extend_the_automatic_window(): void
    {
        $work = $this->submit();
        $sequence = Http::sequence();
        $delays = [15, 30, 60, 120, 240, 480, 900, 901];
        foreach ($delays as $delay) {
            $sequence->push([], 429, $delay === 901 ? ['Retry-After' => '901'] : []);
        }
        $sequence->push([], 503, ['Retry-After' => '86401']);
        Http::fake([self::URL => $sequence]);
        foreach ($delays as $delay) {
            $this->runNext();
            $this->assertEquals(now()->addSeconds($delay), $work->refresh()->hero_due_at);
            $this->assertNull(Queue::connection('database')->pop('registration-responses'));
            $this->travel($delay)->seconds();
        }
        $this->runNext();
        $this->assertSame('held', $work->refresh()->hero_state);
        $this->assertEquals(now()->addSeconds(86401), $work->hero_due_at);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(9);
    }

    public function test_reconciliation_blocks_only_the_same_pair_and_each_request_keeps_its_deadline(): void
    {
        $held = $this->submit();
        $later = $this->submit();
        $other = $this->submit('other@example.test');
        Http::fake([self::URL => Http::sequence()
            ->push('{"status":409,"code":"reconciliation_required"}', 409,
                ['Content-Type' => 'application/problem+json', 'TG-Request-Id' => $held->hero_request_id])
            ->push(['hero_status' => 'registration_complete', 'xp_status' => 'recorded',
                'next_step_url' => null, 'next_step_expires_at' => null], 200,
                ['TG-Request-Id' => $other->hero_request_id, 'Cache-Control' => 'no-store'])]);
        $this->runNext();
        $this->runNext();
        $this->runNext();
        $this->assertSame('held', $held->refresh()->hero_state);
        $this->assertSame('reconciliation_required', $held->hero_error);
        $this->assertSame('waiting', $later->refresh()->hero_state);
        $this->assertSame('complete', $other->refresh()->hero_state);
        $this->travel(24)->hours();
        $this->runNext();
        $this->assertSame('deadline', $later->refresh()->hero_error);
        $this->assertSame(0, $later->hero_attempts);
        Http::assertSentCount(2);
    }

    public function test_early_redelivery_defers_and_copied_or_capture_only_work_is_inert(): void
    {
        $work = $this->submit();
        $work->forceFill(['hero_attempts' => 1, 'hero_claim_until' => now()->addSeconds(30)])->save();
        $this->runNext();
        $this->assertDatabaseHas('jobs', ['available_at' => now()->timestamp + 30]);
        $this->travel(30)->seconds();
        $client = app(HeroClient::class);
        config(['services.hero.work_enabled' => false]);
        for ($i = 0; $i < 6; $i++) {
            $this->runNext();
            $this->travel(5)->minutes();
        }
        config(['services.hero.work_enabled' => true]);
        foreach (['work_enabled' => false, 'base_url' => 'https://other.test'] as $key => $value) {
            $before = config('services.hero.'.$key);
            config(['services.hero.'.$key => $value]);
            $this->runNext();
            $this->travel(5)->minutes();
            config(['services.hero.'.$key => $before]);
        }
        // Change the transport only after the initial read, during the locked claim.
        $reads = 0;
        RegistrationResponse::retrieved(function () use (&$reads) {
            if (++$reads === 2) {
                config(['services.registration_mail.transport' => 'graph']);
            }
        });
        $this->runNext();
        $this->travel(5)->minutes();
        $this->assertSame('graph', config('services.registration_mail.transport'));
        config(['services.registration_mail.transport' => 'smtp', 'services.hero.capture_enabled' => true]);
        $capture = $this->submit();
        config(['services.hero.capture_enabled' => false]);
        (new ResolveHeroRegistration($capture->id))->handle($client);
        $this->assertNull($capture->refresh()->hero_state);
        $this->app->instance('env', 'stage');
        (new ResolveHeroRegistration($work->id))->handle($client);
        $this->app->instance('env', 'testing');
        $foreign = $this->submit();
        $foreign->forceFill(['origin' => 'production'])->save();
        $this->assertSame(1, $work->refresh()->hero_attempts);
        Http::assertNothingSent();
        Http::fake([self::URL => Http::response([], 503)]);
        $this->runNext();
        $this->assertSame(2, $work->refresh()->hero_attempts);
        $this->runNext();
        $this->assertSame(0, $foreign->refresh()->hero_attempts);
        $this->assertDatabaseCount('jobs', 1);
        Http::assertSentCount(1);
    }

    public function test_earlier_arrival_during_http_holds_both_and_preserves_the_award(): void
    {
        $original = $this->submit();
        $award = ['hero_status' => 'registration_complete', 'xp_status' => 'recorded',
            'next_step_url' => null, 'next_step_expires_at' => null];
        Http::fake([self::URL => function () use ($original, $award, &$earlier) {
            $this->travel(-1)->microseconds();
            $earlier = $this->submit();
            $this->travel(1)->microseconds();

            return Http::response($award, 200, ['TG-Request-Id' => $original->hero_request_id, 'Cache-Control' => 'no-store']);
        }]);
        $this->runNext();
        $this->runNext();
        foreach ([$original, $earlier] as $work) {
            $this->assertSame('held', $work->refresh()->hero_state);
            $this->assertSame('acceptance_order_conflict', $work->hero_error);
            $this->assertNull($work->hero_claim_until);
        }
        $this->assertSame($award, $original->hero_result);
        $this->assertStringNotContainsString('recorded', $original->getRawOriginal('hero_result'));
        $this->assertSame(0, $earlier->hero_attempts);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(1);
    }

    private function officer(): User
    {
        $this->withoutVite();
        config(['services.microsoft.tenant' => $tenant = (string) Str::uuid()]);

        return User::factory()->create(['microsoft_tenant_id' => $tenant, 'microsoft_object_id' => (string) Str::uuid()]);
    }

    public function test_officer_reconciles_once_with_original_request_and_no_second_award(): void
    {
        $item = $this->submit();
        $deadline = $item->hero_deadline;
        $this->travel(24)->hours();
        $this->runNext();
        $path = '/admin/hero-recovery';
        $post = $path.'/'.$item->id;
        $yes = ['reconciled' => 'on'];
        $this->post($post, $yes)->assertRedirect(route('login'));
        $officer = $this->officer();
        $this->actingAs(User::factory()->create());
        $this->get($path)->assertForbidden();
        $this->post($post, $yes)->assertForbidden();
        $this->actingAs($officer);
        $this->get($path)->assertOk()->assertSee('Retry once')->assertDontSee($item->hero_request_id)
            ->assertDontSee('river@example.test');
        $this->post($post)->assertSessionHasErrors('reconciled');
        $this->assertDatabaseEmpty('jobs');
        $this->post($post, $yes)->assertRedirect($path);
        $this->post($post, $yes)->assertRedirect($path);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame($officer->id, $item->refresh()->hero_retry_by);
        $this->assertSame('queued', $item->hero_retry_outcome);
        Http::fake([self::URL => Http::response(['hero_status' => 'registration_complete', 'xp_status' => 'already_recorded',
            'next_step_url' => null, 'next_step_expires_at' => null], 200,
            ['TG-Request-Id' => $item->hero_request_id, 'Cache-Control' => 'no-store'])]);
        ResolveHeroRegistration::dispatch($item->id);
        $this->runNext();
        $this->runNext();
        $this->assertSame('complete', $item->refresh()->hero_retry_outcome);
        $this->assertEquals($deadline, $item->hero_deadline);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('TG-Request-Id', $item->hero_request_id)
            && $r->data() === $item->hero_payload);
    }

    public function test_officer_cannot_override_a_conflict_delay_predecessor_or_replay_expiry(): void
    {
        $this->actingAs($this->officer());
        $item = $this->submit();
        $next = $this->submit();
        $this->travel(24)->hours();
        $this->runNext();
        $this->runNext();
        $retry = fn ($row) => $this->post('/admin/hero-recovery/'.$row->id, ['reconciled' => 'on'])->assertRedirect();
        $retry($next);
        $item->refresh()->forceFill(['hero_error' => 'request_id_conflict'])->save();
        $retry($item);
        $item->forceFill(['hero_error' => 'rate_limited', 'hero_due_at' => now()->addMinute()])->save();
        $retry($item);
        $this->assertDatabaseEmpty('jobs');
        $this->travel(1)->minutes();
        $retry($item);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(6)->days();
        $this->runNext();
        $this->assertSame('replay_expired', $item->refresh()->hero_retry_outcome);
        $retry($next);
        $this->assertDatabaseEmpty('jobs');
        Http::assertNothingSent();
    }

    public function test_failed_and_interrupted_officer_attempts_never_restart_automatic_retries(): void
    {
        $this->actingAs($this->officer());
        $temporary = $this->submit();
        $interrupted = $this->submit('interrupted@example.test');
        Http::fake([self::URL => Http::sequence()
            ->push([], 429, ['Retry-After' => '86400'])->push([], 503)]);
        $this->runNext();
        $this->travel(24)->hours();
        $this->runNext();
        foreach ([$temporary, $interrupted] as $row) {
            $this->post('/admin/hero-recovery/'.$row->id, ['reconciled' => 'on'])->assertRedirect();
        }
        $interrupted->refresh()->forceFill([
            'hero_retry_outcome' => 'started', 'hero_claim_until' => now()->subSecond(),
        ])->save();
        $this->runNext();
        $this->runNext();
        $this->assertSame('temporarily_unavailable', $temporary->refresh()->hero_retry_outcome);
        $this->assertSame('uncertain', $interrupted->refresh()->hero_retry_outcome);
        foreach ([$temporary, $interrupted] as $row) {
            $this->assertSame('held', $row->hero_state);
            $this->assertFalse($row->retryAvailable());
        }
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(2);
        Http::assertSentInOrder(array_fill(0, 2, fn (Request $request) =>
            $request->hasHeader('TG-Request-Id', $temporary->hero_request_id) && $request->data() === $temporary->hero_payload));
    }

    public function test_operator_preview_has_only_the_fixed_synthetic_input(): void
    {
        Http::fake([self::URL => fn (Request $r) => Http::response([
            'dry_run' => true, 'planned_hero_status' => 'invitation_ready', 'planned_xp_status' => 'recorded',
            'next_step_url' => null, 'next_step_expires_at' => null,
        ], 200, ['TG-Request-Id' => $r->header('TG-Request-Id')[0], 'Cache-Control' => 'no-store'])]);
        $this->artisan('hero:dry-run')->expectsOutputToContain('invitation_ready')->assertSuccessful();
        $this->app->instance('env', 'stage');
        $this->artisan('hero:dry-run')->assertFailed();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['dry_run'] === true && $r['email_address'] === 'ribbon-preview@example.test');
        $this->assertDatabaseEmpty('registration_responses');
        $this->assertDatabaseEmpty('jobs');
    }
}
