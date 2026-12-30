<?php

namespace Tests\Feature;

use App\Actions\SubmitRegistration;
use App\Jobs\SyncNewsletterContact;
use App\Models\Event;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Services\MailchimpAudience;
use App\Support\RegistrationConfirmation;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class NewsletterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://us1.api.mailchimp.com/3.0';

    private const MEMBERS = self::HOST.'/lists/testid/members';

    private const EMAIL = 'newsletter@example.test';

    private const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->freezeTime();
        config([
            'queue.default' => 'sync',
            'services.turnstile' => ['site_key' => 'site-test', 'secret_key' => 'secret-test'],
            'services.mailchimp' => [
                'enabled' => true, 'api_key' => 'synthetic-key', 'server_prefix' => 'us1',
                'audience_id' => 'testid', 'audience_name' => 'Newsletter TEST',
                'first_name_tag' => 'FNAME', 'last_name_tag' => 'LNAME',
            ],
        ]);
        Http::preventStrayRequests();
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_public_acceptance_queues_in_the_database_and_shows_only_the_exact_submission_receipt(): void
    {
        Http::fake([
            self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register']),
            $this->memberUrl().'*' => Http::sequence()->pushResponse($this->absent())->push($this->member('pending')),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::response($this->member('pending')),
        ]);

        $receipt = $this->submit();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('registrations', 1);
        Http::assertSentCount(1);
        $this->get($this->receiptUrl($receipt))->assertOk()->assertViewHas('showNewsletterConfirmation', false)
            ->assertSee('Thank you for registering!')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => false]);

        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $job->fire();
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->url() === self::MEMBERS && $request->method() === 'POST'
            && $request->data() === [
                'email_address' => self::EMAIL, 'status' => 'pending',
                'merge_fields' => ['FNAME' => 'Avery', 'LNAME' => 'Fixture'],
            ]);

        $this->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => true])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get($this->receiptUrl($receipt))->assertViewHas('showNewsletterConfirmation', true)
            ->assertSee('Check your inbox for a Mailchimp email')->assertDontSee(self::EMAIL);
        $repeat = $this->submit();
        $this->getJson($this->statusUrl($repeat))->assertExactJson(['confirmation_requested' => false]);
        $this->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => true]);
        $this->assertDatabaseCount('jobs', 1);
        Queue::connection('database')->pop()->fire();
        Http::assertSentCount(6);
        $this->getJson($this->statusUrl($repeat))->assertExactJson(['confirmation_requested' => false]);
        $this->assertDatabaseCount('jobs', 0);

        $this->travel(31)->minutes();
        $this->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => false]);
        $this->travel(-31)->minutes();
        $this->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => true]);
        session()->invalidate();
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())
            ->getJson($this->statusUrl($receipt))->assertExactJson(['confirmation_requested' => false]);
        $this->get($this->receiptUrl($receipt))->assertViewHas('newsletterReceipt', null);
    }

    public function test_captured_confirmations_keep_personal_results_out_of_public_receipts(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
        config(['services.hero.capture_enabled' => true]);
        $id = $this->submit();
        $registration = Registration::sole();
        $public = $this->get($this->receiptUrl($id))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Thank you for registering!')->assertDontSee('newsletter-confirmation')
            ->assertDontSee('fetch(')->assertDontSee('Check your inbox')->assertDontSee(self::EMAIL)->getContent();
        $registration->forceFill(['confirmation_requested' => true])->save();
        $this->getJson($this->statusUrl($id))->assertNotFound();
        $this->assertSame($public, $this->get($this->receiptUrl($id))->getContent());
        $this->submit(false);
        $this->assertSame($public, $this->get(route('registrations.thank-you'))->getContent());
        $this->assertNull(session('newsletter_receipts'));
        $neither = Registration::latest('id')->firstOrFail();
        $payload = $neither->response->hero_payload;
        $neither->response->hero_payload = ['first_name' => '<Example>'] + $payload;
        $plain = RegistrationConfirmation::render($neither);
        $this->assertStringContainsString('Hello &lt;Example&gt;!', $plain);
        $this->assertStringContainsString('Tabletop Gaymers Hero program', $plain);
        $this->assertStringNotContainsString('Newsletter', $plain);
        $this->assertStringNotContainsString('Giveaway', $plain);

        $hero = [
            'hero_status' => 'registration_required', 'xp_status' => 'already_recorded',
            'next_step_url' => 'https://tg-hero.test/onboarding/'.Str::uuid(),
            'next_step_expires_at' => now()->addHour()->toISOString(),
        ];
        $private = RegistrationConfirmation::render($registration, 'pending', $hero, true);
        $this->assertStringContainsString('original Mailchimp confirmation', $private);
        $this->assertStringContainsString('Complete your Hero registration', $private);
        $this->assertStringContainsString('We already recorded', $private);
        $this->assertStringNotContainsString('Giveaway', $private);
        $fallback = RegistrationConfirmation::render($registration, 'retrying', $hero);
        $this->assertStringContainsString('We’ll try again', $fallback);
        $this->assertStringContainsString('Tabletop Gaymers Hero program', $fallback);
        $this->assertStringNotContainsString('/onboarding/', $fallback);
        $this->assertStringNotContainsString('XP', $fallback);
        $unsafe = ['next_step_url' => 'https://other.test/onboarding/'.Str::uuid()] + $hero;
        $this->assertStringNotContainsString('other.test', RegistrationConfirmation::render($registration, 'held', $unsafe, true));
        $this->travel(1)->hour();
        $this->assertStringNotContainsString('/onboarding/', RegistrationConfirmation::render($registration, 'held', $hero, true));
        $this->assertDatabaseCount('jobs', 1);
        Http::assertSentCount(2);
    }

    public function test_unchecked_or_disabled_leaves_registration_and_giveaway_intact_without_mailchimp_work(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
        $event = new Event([
            'name' => 'Fixture', 'start_date' => today('UTC')->toDateString(),
            'stop_date' => today('UTC')->toDateString(), 'timezone' => 'UTC',
            'starts_at' => now('UTC')->subHour(), 'ends_at' => now('UTC')->addHour(), 'giveaway_enabled' => true,
        ]);
        $event->slug = 'newsletter-fixture';
        $event->save();
        $this->submit(false, $event);
        config(['services.mailchimp.enabled' => false]);
        $this->submit(true, $event);

        $this->assertDatabaseCount('registrations', 2);
        $this->assertDatabaseCount('giveaway_entries', 2);
        $this->assertDatabaseEmpty('newsletter_syncs');
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(2);
    }

    public function test_existing_members_of_all_statuses_settle_without_a_write_or_notice(): void
    {
        foreach (['subscribed', 'unsubscribed', 'pending', 'archived', 'cleaned', 'transactional'] as $status) {
            $email = "{$status}@example.test";
            $sync = $this->recordWork($email);
            Http::fake([$this->memberUrl($email).'*' => Http::response($this->member($status, $email))]);

            $this->runJob($sync);

            $this->assertSame('existing', $sync->refresh()->outcome);
            $this->assertSame('complete', $sync->state);
            $this->assertFalse($sync->latestRegistration->confirmation_requested);
            Http::assertSentCount(1);
            Http::assertSent(fn (Request $request) => $request->method() === 'GET');
        }
    }

    public function test_a_later_opt_in_rechecks_completed_work_and_can_create_an_address_mailchimp_removed(): void
    {
        $sync = $this->recordWork();
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->push($this->member('pending'))->pushResponse($this->absent()),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::response($this->member('pending')),
        ]);
        $this->runJob($sync);
        $this->assertSame('complete', $sync->refresh()->state);
        $old = $sync->latestRegistration;
        $target = $sync->target_key;

        $this->travel(61)->days();
        $newWork = $this->recordWork(name: 'Later');
        $this->assertSame($sync->id, $newWork->id);
        $this->assertSame($target, $newWork->target_key);
        $this->assertSame('pending', $newWork->state);
        $this->assertFalse($newWork->latestRegistration->confirmation_requested);
        $this->runJob($newWork);

        $this->assertSame('confirmation_requested', $newWork->refresh()->outcome);
        $this->assertTrue($newWork->latestRegistration->confirmation_requested);
        $this->assertFalse($old->refresh()->confirmation_requested);
        Http::assertSentCount(4);
    }

    public function test_wrong_audience_name_and_unverified_member_404_never_create(): void
    {
        $sync = $this->recordWork();
        Http::fake([
            $this->memberUrl().'*' => $this->absent(),
            self::HOST.'/lists/testid?*' => Http::response(['id' => 'testid', 'name' => 'Wrong audience']),
        ]);
        $this->runJob($sync);
        $this->assertSame('audience_mismatch', $sync->refresh()->outcome);
        $this->assertSame('failed', $sync->state);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $other = $this->recordWork('nojson@example.test');
        Http::fake([$this->memberUrl('nojson@example.test').'*' => Http::response('unverified 404', 404)]);
        $this->runJob($other);
        $this->assertSame('member_lookup', $other->refresh()->outcome);
        $this->assertSame('failed', $other->state);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_duplicate_creation_race_is_confirmed_by_lookup_and_never_gets_the_notice(): void
    {
        $sync = $this->recordWork();
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->pushResponse($this->absent())->push($this->member('pending')),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::response(['title' => 'Member Exists'], 400),
        ]);
        $this->runJob($sync);

        $this->assertSame('existing', $sync->refresh()->outcome);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        Http::assertSentCount(4);
    }

    public function test_unrelated_validation_failure_is_held_and_local_registration_survives(): void
    {
        $sync = $this->recordWork();
        Http::fake([
            $this->memberUrl().'*' => $this->absent(),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::response(['title' => 'Validation Error'], 400),
        ]);
        $this->runJob($sync);
        $this->assertSame('failed', $sync->refresh()->state);
        $this->assertSame(400, $sync->http_status);
        $this->assertDatabaseCount('registrations', 1);
        $this->runJob($sync);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_ambiguous_create_is_reconciled_without_retrying_or_claiming_an_email_for_that_submission(): void
    {
        $sync = $this->recordWork();
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->pushResponse($this->absent())->push($this->member('pending')),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::failedConnection('synthetic timeout'),
        ]);
        $this->runJob($sync);
        $this->assertSame('pending', $sync->refresh()->state);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->travel(31)->seconds();
        $this->runJob($sync);

        $this->assertSame('existing', $sync->refresh()->outcome);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_a_live_claim_blocks_a_second_worker_and_the_latest_registration_before_create_gets_the_notice(): void
    {
        $sync = $this->recordWork();
        $first = $sync->latestRegistration;
        $new = null;
        Http::fake([
            $this->memberUrl().'*' => function () use ($sync, &$new) {
                $this->runJob($sync);
                $new = $this->recordWork(name: 'Newest')->latestRegistration;

                return $this->absent();
            },
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::response($this->member('pending')),
        ]);
        $this->runJob($sync);

        $this->assertSame(1, $sync->refresh()->attempts);
        $this->assertSame($new->id, $sync->handled_registration_id);
        $this->assertFalse($first->refresh()->confirmation_requested);
        $this->assertTrue($new->refresh()->confirmation_requested);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['merge_fields']['FNAME'] === 'Newest');
        Http::assertSentCount(3);
    }

    public function test_a_registration_arriving_during_create_does_not_inherit_the_receipt(): void
    {
        $sync = $this->recordWork();
        $first = $sync->latestRegistration;
        Http::fake([
            $this->memberUrl().'*' => $this->absent(),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => function () {
                $this->recordWork(name: 'Later');

                return Http::response($this->member('pending'));
            },
        ]);
        $this->runJob($sync);

        $this->assertSame('complete', $sync->refresh()->state);
        $this->assertSame($first->id, $sync->handled_registration_id);
        $this->assertTrue($first->refresh()->confirmation_requested);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->runJob($sync);
        Http::assertSentCount(3);
    }

    public function test_queue_insert_failure_rolls_back_all_registration_writes_and_allows_a_retry(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
        config(['queue.connections.database.after_commit' => true, 'services.hero.capture_enabled' => true]);
        $event = new Event([
            'name' => 'Fixture', 'start_date' => today('UTC')->toDateString(),
            'stop_date' => today('UTC')->toDateString(), 'timezone' => 'UTC',
            'starts_at' => now('UTC')->subHour(), 'ends_at' => now('UTC')->addHour(),
            'giveaway_enabled' => true,
        ]);
        $event->slug = 'atomic-newsletter-fixture';
        $event->save();
        $attemptId = (string) Str::uuid();
        $answers = [
            'first_name' => 'Robert', 'last_name' => 'Fixture', 'email' => self::EMAIL,
            'giveaway_answer' => true, 'selected_event_id' => $event->id,
            'newsletter' => true, 'cf-turnstile-response' => 'test-token',
        ];

        DB::unprepared("CREATE TEMP TRIGGER reject_newsletter_job BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'synthetic queue outage'); END");
        try {
            app(SubmitRegistration::class)->handle($attemptId, $answers);
            $this->fail('The registration accepted a failed queue insert.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('synthetic queue outage', $error->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER reject_newsletter_job');
        }

        foreach (['registrations', 'registration_responses', 'giveaway_entries', 'newsletter_syncs', 'jobs'] as $table) {
            $this->assertDatabaseEmpty($table);
        }

        app(SubmitRegistration::class)->handle($attemptId, $answers);
        foreach (['registrations', 'registration_responses', 'giveaway_entries', 'newsletter_syncs', 'jobs'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }

        Http::assertSentCount(2);
    }

    public function test_scheduler_recovers_an_expired_worker_claim(): void
    {
        Http::fake([$this->memberUrl().'*' => Http::response($this->member('pending'))]);
        $sync = $this->recordWork();
        $firstDispatch = now('UTC')->addSeconds(120);
        $sync->forceFill([
            'claim_token' => (string) Str::uuid(), 'claim_until' => $firstDispatch, 'attempts' => 1,
            'dispatch_after' => $firstDispatch,
        ])->save();

        $this->artisan('newsletter:recover')->assertSuccessful();
        $this->assertDatabaseEmpty('jobs');
        $this->travel(121)->seconds();
        $this->artisan('newsletter:recover')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotNull($sync->refresh()->queue_token);

        Queue::connection('database')->pop()->fire();
        $this->assertSame('existing', $sync->refresh()->outcome);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
    }

    public function test_database_queue_releases_with_escalating_delays_and_honors_retry_after(): void
    {
        $this->travelTo(now()->startOfSecond());
        $sync = $this->recordWork();
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $queue = Queue::connection('database');
        Http::fake([$this->memberUrl().'*' => Http::sequence()
            ->push([], 429)->push([], 429, ['Retry-After' => '86401'])
            ->whenEmpty(Http::response([], 429))]);
        $uuid = null;
        foreach ([15, 86401, 60, 120, 240, 480, 900] as $index => $delay) {
            $job = $queue->pop();
            $this->assertNotNull($job);
            $uuid ??= $job->uuid();
            $this->assertSame($uuid, $job->uuid());
            $job->fire();
            $this->assertTrue($job->isReleased());
            $this->assertDatabaseCount('jobs', 1);
            $this->assertSame($index + 1, $sync->refresh()->attempts);
            $this->assertEquals(now('UTC')->addSeconds($delay), $sync->next_attempt_at);
            $this->assertDatabaseHas('jobs', ['available_at' => now()->timestamp + $delay, 'reserved_at' => null]);
            $this->travel($delay - 1)->seconds();
            $this->assertNull($queue->pop());
            $this->travel(1)->second();
            if ($delay === 900) {
                $this->artisan('newsletter:recover')->assertSuccessful();
                $this->assertDatabaseCount('jobs', 1);
            }
        }
        $queue->pop()->fire();

        $this->assertSame('failed', $sync->refresh()->state);
        $this->assertSame(8, $sync->attempts);
        $this->assertNull($sync->queue_token);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(8);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $held = $this->recordWork('long-delay@example.test');
        SyncNewsletterContact::enqueueIfDue($held->id);
        Http::fake([$this->memberUrl('long-delay@example.test').'*' => Http::response([], 429, [
            'Retry-After' => '9999999999999999999999',
        ])]);
        $queue->pop()->fire();
        $this->assertSame('failed', $held->refresh()->state);
        $this->assertSame(NewsletterSync::RETRY_AFTER_OUT_OF_RANGE, $held->outcome);
        $this->assertNull($held->next_attempt_at);
        $this->artisan('newsletter:recover', ['--retry' => (string) $held->id])->assertFailed();
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(1);
    }

    public function test_early_database_redelivery_defers_an_interrupted_claim_without_spending_an_attempt(): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['queue.connections.database.retry_after' => 90]);
        $sync = $this->recordWork();
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $queue = Queue::connection('database');
        $original = $queue->pop();
        $this->assertNotNull($original);
        $deadline = now('UTC')->addSeconds(120);
        $sync->forceFill(['claim_token' => (string) Str::uuid(), 'claim_until' => $deadline, 'attempts' => 1])->save();
        Http::fake([$this->memberUrl().'*' => Http::response($this->member('pending'))]);

        $this->travel(90)->seconds();
        $redelivery = $queue->pop();
        $this->assertSame($original->getJobId(), $redelivery->getJobId());
        $redelivery->fire();
        $this->assertTrue($redelivery->isReleased());
        $this->assertSame(1, $sync->refresh()->attempts);
        $this->assertDatabaseHas('jobs', ['available_at' => $deadline->timestamp, 'reserved_at' => null, 'attempts' => 2]);
        Http::assertNothingSent();

        $this->travel(30)->seconds();
        $this->artisan('newsletter:recover')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $queue->pop()->fire();
        $this->assertSame('existing', $sync->refresh()->outcome);
        $this->assertSame(2, $sync->attempts);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(1);
    }

    public function test_database_release_failure_preserves_the_reservation_and_the_durable_claim(): void
    {
        $this->travelTo(now()->startOfSecond());
        $sync = $this->recordWork();
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        Http::fake([$this->memberUrl().'*' => Http::response([], 429)]);

        DB::unprepared("CREATE TEMP TRIGGER reject_newsletter_release BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'synthetic queue release outage'); END");
        try {
            $job->fire();
            $this->fail('The job finished despite a failed release insert.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('synthetic queue release outage', $error->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER reject_newsletter_release');
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['id' => $job->getJobId(), 'reserved_at' => now()->timestamp]);
        $this->assertSame('pending', $sync->refresh()->state);
        $this->assertNotNull($sync->queue_token);
        $this->assertNotNull($sync->claim_token);
        $this->assertSame(1, $sync->attempts);
        $this->assertNull($sync->http_status);
        Http::assertSentCount(1);
    }

    public function test_legacy_database_job_is_replaced_with_a_delay_capable_owned_job(): void
    {
        $sync = $this->recordWork();
        $legacy = new SyncNewsletterContact($sync->id);
        $legacy->tries = 1;
        Bus::dispatch($legacy);
        $queue = Queue::connection('database');
        $job = $queue->pop();
        $this->assertSame(1, $job->maxTries());
        $this->assertStringNotContainsString('queueToken', $job->payload()['data']['command']);
        Http::fake([$this->memberUrl().'*' => Http::response($this->member('subscribed'))]);
        $job->fire();
        Http::assertNothingSent();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotNull($sync->refresh()->queue_token);
        $replacement = $queue->pop();
        $this->assertGreaterThan(8, $replacement->maxTries());
        $replacement->fire();
        $this->assertSame('existing', $sync->refresh()->outcome);
        $this->assertSame(1, $sync->attempts);
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_disabled_mailchimp_skips_dispatch_and_relinquishes_a_consumed_job(): void
    {
        $sync = $this->recordWork();
        Http::fake([$this->memberUrl().'*' => Http::response($this->member('subscribed'))]);
        config(['services.mailchimp.enabled' => false]);
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $this->assertDatabaseEmpty('jobs');

        config(['services.mailchimp.enabled' => true]);
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $this->assertNotNull($sync->refresh()->queue_token);
        config(['services.mailchimp.enabled' => false]);
        Queue::connection('database')->pop()->fire();
        $this->assertDatabaseEmpty('jobs');
        $this->assertNull($sync->refresh()->queue_token);
        $this->assertSame('pending', $sync->state);
        $this->assertSame(0, $sync->attempts);
        Http::assertNothingSent();

        config(['services.mailchimp.enabled' => true]);
        $this->artisan('newsletter:recover')->assertSuccessful();
        Queue::connection('database')->pop()->fire();
        $this->assertSame('existing', $sync->refresh()->outcome);
        Http::assertSentCount(1);
    }

    public function test_fresh_consent_uses_the_new_configured_audience_without_retargeting_old_work(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
        $old = $this->recordWork();
        $oldTarget = $old->target_key;
        config(['services.mailchimp.audience_id' => 'other', 'services.mailchimp.audience_name' => 'Other Test']);
        $this->runJob($old);
        $this->assertSame('target_changed', $old->refresh()->outcome);
        $this->artisan('newsletter:recover', ['--retry' => (string) $old->id])->assertFailed();
        Http::assertNothingSent();

        $receipt = $this->submit();
        $new = NewsletterSync::whereKeyNot($old->id)->sole();
        $this->assertNotSame($oldTarget, $new->target_key);
        $this->assertSame($new->email_key, $old->email_key);
        $this->assertSame($receipt, $new->latestRegistration->submission_attempt_id);
        $newMembers = self::HOST.'/lists/other/members';
        Http::fake([
            $newMembers.'/'.md5(self::EMAIL).'*' => $this->absent(),
            self::HOST.'/lists/other?*' => Http::response(['id' => 'other', 'name' => 'Other Test']),
            $newMembers => Http::response(array_replace($this->member('pending'), ['list_id' => 'other'])),
        ]);
        Queue::connection('database')->pop()->fire();
        $this->assertSame('confirmation_requested', $new->refresh()->outcome);
        $this->assertTrue($new->latestRegistration->confirmation_requested);
        $this->assertFalse($old->latestRegistration->confirmation_requested);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === $newMembers);

        config(['services.mailchimp.audience_id' => 'testid', 'services.mailchimp.audience_name' => 'Newsletter TEST']);
        Http::fake([$this->memberUrl().'*' => Http::response($this->member('archived'))]);
        $this->artisan('newsletter:recover', ['--retry' => (string) $old->id])->assertSuccessful();
        Queue::connection('database')->pop()->fire();
        $this->assertSame($oldTarget, $old->refresh()->target_key);
        $this->assertSame('existing', $old->outcome);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_missing_target_coalesces_without_moving_work_to_a_configured_audience(): void
    {
        Http::fake();
        config(['services.mailchimp.audience_id' => null]);
        $first = $this->recordWork();
        $second = $this->recordWork();
        $this->assertSame($first->id, $second->id);
        $this->assertNotSame($first->latest_registration_id, $second->latest_registration_id);
        $this->assertNotNull($second->target_key);
        $this->assertSame('configuration', $second->outcome);
        $this->assertSame('failed', $second->state);
        $this->assertNull($second->next_attempt_at);

        config(['services.mailchimp.audience_id' => 'testid']);
        $this->artisan('newsletter:recover', ['--retry' => (string) $second->id])->assertFailed();
        $this->assertNotSame($second->id, $this->recordWork()->id);
        Http::assertNothingSent();
    }

    #[DataProvider('finalCreateReadbacks')]
    public function test_final_create_timeout_has_one_lookup_only_reconciliation(int $status, string $state, string $outcome): void
    {
        $this->travelTo(now()->startOfSecond());
        $sync = $this->recordWork();
        $sync->forceFill(['attempts' => NewsletterSync::MAX_ATTEMPTS - 1])->save();
        SyncNewsletterContact::enqueueIfDue($sync->id);
        $queue = Queue::connection('database');
        $readback = match ($status) {
            200 => Http::response($this->member('pending')),
            404 => $this->absent(),
            503 => Http::response([], 503),
        };
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->pushResponse($this->absent())->pushResponse($readback),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::failedConnection('synthetic final create timeout'),
        ]);

        $job = $queue->pop();
        $job->fire();
        $this->assertTrue($job->isReleased());
        $this->assertSame('pending', $sync->refresh()->state);
        $this->assertSame(NewsletterSync::MAX_ATTEMPTS, $sync->attempts);
        $this->assertEquals(now('UTC')->addSeconds(30), $sync->next_attempt_at);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->travel(31)->seconds();
        $queue->pop()->fire();

        $this->assertSame($state, $sync->refresh()->state);
        $this->assertSame($outcome, $sync->outcome);
        $this->assertSame(NewsletterSync::MAX_ATTEMPTS + 1, $sync->attempts);
        $this->assertFalse($sync->latestRegistration->confirmation_requested);
        $this->assertNull($sync->next_attempt_at);
        $this->artisan('newsletter:recover', ['--retry' => (string) $sync->id])->assertFailed();
        $this->travel(1)->day();
        $this->assertNull($queue->pop());
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        Http::assertSentCount(4);
    }

    public static function finalCreateReadbacks(): array
    {
        return [
            'create landed' => [200, 'complete', 'existing'],
            'member absent' => [404, 'failed', 'reconciliation_absent'],
            'lookup unavailable' => [503, 'failed', 'reconciliation_failed'],
        ];
    }

    public function test_paused_worker_keeps_legacy_and_response_consent_separate_in_both_orders(): void
    {
        $this->travelTo(now()->startOfSecond());
        $queue = Queue::connection('database');
        foreach ([true, false] as $legacyFirst) {
            $email = $legacyFirst ? 'legacy-first@example.test' : 'response-first@example.test';
            $legacy = function () use ($email) {
                $sync = $this->recordWork($email, 'Legacy');
                SyncNewsletterContact::enqueueIfDue($sync->id);

                return Registration::where('email', $email)->where('first_name', 'Legacy')->sole();
            };
            if ($legacyFirst) {
                $old = $legacy();
            }
            $new = $this->participant('Response', email: $email);
            if (! $legacyFirst) {
                $old = $legacy();
            }
            $reads = Http::sequence()->pushResponse($this->absent());
            if ($legacyFirst) {
                $reads->push($this->member('pending', $email));
            } else {
                $reads->pushResponse($this->absent());
            }
            Http::fake([
                $this->memberUrl($email).'*' => $reads,
                self::HOST.'/lists/testid?*' => $this->audience(),
                self::MEMBERS => fn (Request $request) => Http::response($this->member('pending', $request['email_address'])),
            ]);
            $this->assertDatabaseCount('jobs', 1);
            $queue->pop()->fire();
            $this->assertSame($legacyFirst, $old->refresh()->confirmation_requested);
            $this->assertSame($legacyFirst ? 'waiting' : 'held', $new->refresh()->response->newsletter_outcome);
            $this->assertDatabaseCount('jobs', 1);
            $queue->pop()->fire();
            $this->assertTrue($old->refresh()->confirmation_requested);
            $this->assertFalse($new->refresh()->confirmation_requested);
            $this->assertSame($legacyFirst ? 'pending' : 'held', $new->response->newsletter_outcome);
            $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST');
            $this->assertCount(1, $posts);
            $this->assertSame('Legacy', $posts->first()[0]['merge_fields']['FNAME']);
            $this->assertDatabaseEmpty('jobs');
        }
    }

    public function test_uncertain_legacy_write_stays_lookup_only_after_fresh_consent(): void
    {
        $this->travelTo(now()->startOfSecond());
        $sync = $this->recordWork();
        SyncNewsletterContact::enqueueIfDue($sync->id);
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->pushResponse($this->absent())->pushResponse($this->absent()),
            self::HOST.'/lists/testid?*' => $this->audience(),
            self::MEMBERS => Http::failedConnection(),
        ]);
        $queue = Queue::connection('database');
        $queue->pop()->fire();
        $this->assertTrue($sync->refresh()->write_uncertain);
        $new = $this->participant('Later');
        $this->travel(16)->seconds();
        $queue->pop()->fire();
        $this->assertSame('reconciliation_absent', $sync->refresh()->outcome);
        $this->assertTrue($sync->write_uncertain);
        $this->assertSame('held', $new->refresh()->response->newsletter_outcome);
        $this->assertSame('held', $this->participant('Still held')->response->newsletter_outcome);
        $this->assertDatabaseEmpty('jobs');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_copied_work_is_inert_and_audience_changes_do_not_reassign_outcomes(): void
    {
        $original = $this->participant('First');
        $sync = NewsletterSync::sole();
        $job = new SyncNewsletterContact($sync->id, $sync->queue_token);
        foreach (['stage', 'production'] as $env) {
            $this->app->instance('env', $env);
            $job->handle(app(MailchimpAudience::class));
            $this->assertSame(0, $sync->refresh()->attempts);
        }
        $this->app->instance('env', 'testing');
        config(['services.mailchimp.audience_id' => 'other']);
        $new = $this->participant('Second');
        $queue = Queue::connection('database');
        $queue->pop()->fire();
        $this->assertSame('held', $original->refresh()->response->newsletter_outcome);
        $this->assertSame('waiting', $new->refresh()->response->newsletter_outcome);
        Http::assertNothingSent();
        Http::fake([self::HOST.'/lists/other/members/*' => Http::response(['list_id' => 'other'] + $this->member('archived'))]);
        $queue->pop()->fire();
        $this->assertSame('archived', $new->refresh()->response->newsletter_outcome);
        $this->assertSame('held', $original->refresh()->response->newsletter_outcome);
        Http::assertSentCount(1);
    }

    private function participant(string $name, bool $consent = true, string $email = self::EMAIL): Registration
    {
        config(['services.hero.capture_enabled' => true, 'services.turnstile.test_mode' => true]);

        return app(SubmitRegistration::class)->handle((string) Str::uuid(), [
            'first_name' => $name, 'last_name' => 'Fixture', 'email' => $email, 'newsletter' => $consent,
        ]);
    }

    public function test_waiting_response_query_failure_keeps_email_out_of_worker_errors(): void
    {
        $this->travelTo(now()->startOfSecond());
        $participant = $this->participant('Private');
        $job = Queue::connection('database')->pop();
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            if (str_contains($sql, 'registration_responses') && in_array(self::EMAIL, $bindings, true)) {
                throw new QueryException('sqlite', $sql, $bindings, new RuntimeException('Synthetic query failure'));
            }
        });

        try {
            $job->fire();
            $this->fail('The claim query should have failed.');
        } catch (RuntimeException $error) {
            $this->assertSame('Registration job failed. Job ID: '.$job->getJobId(), $error->getMessage());
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString(self::EMAIL, (string) $error);
        }
        $this->assertSame('waiting', $participant->refresh()->response->newsletter_outcome);
        $this->assertSame(0, NewsletterSync::sole()->attempts);
        Http::assertNothingSent();
    }

    public function test_newsletter_results_belong_only_to_the_claimed_consent_and_target(): void
    {
        $this->travelTo(now()->startOfSecond());
        $first = $this->participant('First');
        $second = $this->participant('Second');
        $unchecked = $this->participant('Declined', false);
        $late = null;
        Http::fake([$this->memberUrl().'*' => function () use (&$late) {
            if ($late === null) {
                $late = $this->participant('Later');

                return Http::response($this->member('pending'));
            }

            return Http::response($this->member('subscribed'));
        }]);
        $queue = Queue::connection('database');
        $this->assertDatabaseCount('jobs', 1);
        $queue->pop()->fire();
        foreach ([$first, $second] as $row) {
            $this->assertSame('pending', $row->refresh()->response->newsletter_outcome);
            $this->assertStringContainsString('Hello '.$row->first_name.'!', RegistrationConfirmation::render($row));
            $this->assertStringContainsString('original Mailchimp confirmation', RegistrationConfirmation::render($row));
        }
        $this->assertNull($unchecked->refresh()->response->newsletter_outcome);
        $this->assertSame('waiting', $late->refresh()->response->newsletter_outcome);
        $queue->pop()->fire();
        $this->assertSame('subscribed', $late->refresh()->response->newsletter_outcome);
        $this->assertSame('pending', $first->refresh()->response->newsletter_outcome);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(2);
    }

    public function test_response_retry_wording_ends_at_exhaustion_and_unsafe_writes_stay_held(): void
    {
        $this->travelTo(now()->startOfSecond());
        $row = $this->participant('Held');
        Http::fake([
            $this->memberUrl().'*' => Http::sequence()->push([], 503)->push([], 503)
                ->push($this->member('transactional'))->pushResponse($this->absent()),
            self::HOST.'/lists/testid?*' => $this->audience(),
        ]);
        $queue = Queue::connection('database');
        $queue->pop()->fire();
        $this->assertStringContainsString('We’ll try again', RegistrationConfirmation::render($row->refresh()));
        config(['services.mailchimp.enabled' => false]);
        $this->assertStringContainsString('sign up yourself', RegistrationConfirmation::render($row));
        config(['services.mailchimp.enabled' => true]);
        $sync = NewsletterSync::sole();
        $sync->forceFill(['attempts' => NewsletterSync::MAX_ATTEMPTS - 1])->save();
        $this->travel(15)->seconds();
        $queue->pop()->fire();
        $this->assertSame('held', $row->refresh()->response->newsletter_outcome);
        $this->assertStringContainsString('sign up yourself', RegistrationConfirmation::render($row));
        foreach (['conditional_write_unverified', 'archive_guard_unverified'] as $index => $reason) {
            if ($index === 0) {
                // Start a separate scenario after the exhausted budget above.
                $sync->forceFill(['state' => 'complete'])->save();
            }
            $next = $this->participant('Another');
            $queue->pop()->fire();
            $this->assertSame($reason, $sync->refresh()->outcome);
            $this->assertSame($index === 0 ? 'transactional' : null, $next->refresh()->response->newsletter_status);
            $this->assertSame('held', $next->response->newsletter_outcome);
            $this->assertFalse($next->confirmation_requested);
        }
        Http::assertSentCount(5);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    private function submit(bool $newsletter = true, ?Event $event = null): string
    {
        $form = $this->get('/')->assertOk();
        $receipt = $form->viewData('attemptId');
        $response = $this->post('/registrations', [
            'submission_attempt_id' => $receipt,
            'submission_attempt_signature' => $form->viewData('attemptSignature'),
            'giveaway_shown' => $form->viewData('giveawayShown'),
            'first_name' => 'Avery', 'last_name' => 'Fixture', 'email' => self::EMAIL, 'email_confirmation' => self::EMAIL,
            'cf-turnstile-response' => 'synthetic', 'newsletter' => $newsletter ? '1' : '0',
            'giveaway_answer' => $event ? '1' : null, 'selected_event_id' => $event ? (string) $event->id : null,
        ])->assertStatus(303);
        $response->assertRedirect($newsletter && config('services.mailchimp.enabled') && ! config('services.hero.capture_enabled')
            ? $this->receiptUrl($receipt) : route('registrations.thank-you'));

        return $receipt;
    }

    private function recordWork(string $email = self::EMAIL, string $name = 'Avery'): NewsletterSync
    {
        return DB::transaction(fn () => NewsletterSync::record(Registration::create([
            'submission_attempt_id' => (string) Str::uuid(), 'accepted_at' => now('UTC'),
            'first_name' => $name, 'last_name' => 'Fixture', 'email' => $email, 'email_key' => $email, 'newsletter' => true,
        ])));
    }

    private function runJob(NewsletterSync $sync): void
    {
        (new SyncNewsletterContact($sync->id))->handle(app(MailchimpAudience::class));
    }

    private function memberUrl(string $email = self::EMAIL): string
    {
        return self::MEMBERS.'/'.md5($email);
    }

    private function member(string $status, string $email = self::EMAIL): array
    {
        return ['id' => md5($email), 'list_id' => 'testid', 'email_address' => $email, 'status' => $status];
    }

    private function absent(): PromiseInterface
    {
        return Http::response(['status' => 404, 'title' => 'Resource Not Found'], 404);
    }

    private function audience(): PromiseInterface
    {
        return Http::response(['id' => 'testid', 'name' => 'Newsletter TEST']);
    }

    private function receiptUrl(string $receipt): string
    {
        return route('registrations.thank-you', compact('receipt'));
    }

    private function statusUrl(string $receipt): string
    {
        return route('registrations.newsletter-receipt', compact('receipt'));
    }
}
