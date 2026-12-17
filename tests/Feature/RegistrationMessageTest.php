<?php

namespace Tests\Feature;

use App\Actions\PruneRecords;
use App\Actions\SubmitRegistration;
use App\Jobs\ResolveHeroRegistration;
use App\Jobs\SendRegistrationMessage;
use App\Models\RegistrationMessage;
use App\Models\RegistrationMessageAttempt;
use App\Models\RegistrationResponse;
use App\Models\User;
use App\Services\RegistrationMail;
use App\Support\RegistrationConfirmation;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class RegistrationMessageTest extends TestCase
{
    use RefreshDatabase;

    private const HERO = 'https://tg-hero.test/api/v1/ribbon-registrations';

    private array $sent = [];

    private ?Closure $onSend = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->startOfSecond());
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://tg-signup.test',
            'services.hero' => ['enabled' => true, 'base_url' => RegistrationResponse::LOCAL_HERO,
                'api_key' => 'synthetic', 'capture_enabled' => false, 'work_enabled' => true],
            'services.turnstile.test_mode' => true, 'services.mailchimp.enabled' => false,
            'services.registration_mail' => ['enabled' => true, 'transport' => 'smtp'],
            'mail.mailers.smtp' => ['host' => 'smtp-testmail.tabletopgaymers.org', 'scheme' => 'smtps',
                'port' => 1025, 'username' => 'synthetic', 'password' => 'synthetic'],
        ]);
        $this->app->instance(RegistrationMail::class, new class(function (Email $email) {
            $this->sent[] = $email;
            if ($this->onSend) {
                ($this->onSend)();
            }
        }) extends RegistrationMail
        {
            public function __construct(private Closure $capture) {}

            protected function deliver(Email $email): void
            {
                ($this->capture)($email);
            }
        });
    }

    private function submit(string $email = 'river@example.test', bool $optIn = false): RegistrationResponse
    {
        return app(SubmitRegistration::class)->handle((string) Str::uuid(), [
            'email' => $email, 'first_name' => 'River', 'last_name' => 'Example', 'newsletter' => $optIn,
        ])->response;
    }

    private function next(): void
    {
        $job = Queue::connection('database')->pop('registration-responses');
        $this->assertNotNull($job);
        $job->fire();
    }

    private function invitation(): array
    {
        return ['hero_status' => 'invitation_ready', 'xp_status' => 'recorded',
            'next_step_url' => RegistrationResponse::LOCAL_HERO.'/invitations/'.Str::uuid(),
            'next_step_expires_at' => now()->addDays(2)->toISOString()];
    }

    private function headers(RegistrationResponse $work): array
    {
        return ['TG-Request-Id' => $work->hero_request_id, 'Cache-Control' => 'no-store'];
    }

    /** Simulate the deployed pair only inside the isolated database, with synthetic credentials. */
    private function graph(): void
    {
        $this->withoutVite();
        $this->app->instance('env', 'production');
        config([
            'services.hero.base_url' => 'https://hero.tabletopgaymers.org',
            'app.url' => 'https://signup.tabletopgaymers.org',
            'services.registration_mail.transport' => 'graph',
            'services.registration_mail.graph' => [
                'tenant_id' => (string) Str::uuid(), 'client_id' => (string) Str::uuid(), 'client_secret' => 'fake',
            ],
            'winner-mail.graph.test_recipient' => 'other@example.test',
        ]);
    }

    public function test_new_disclosure_requires_a_fresh_attempt_but_saved_replay_survives_switches(): void
    {
        $this->withoutVite();
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
        $attempt = function () {
            $form = $this->get('/')->assertOk();

            return [
                'submission_attempt_id' => $form->viewData('attemptId'),
                'submission_attempt_signature' => $form->viewData('attemptSignature'),
                'giveaway_shown' => $form->viewData('giveawayShown'),
            ];
        };
        $answers = ['first_name' => 'Sample', 'last_name' => 'Example',
            'email' => 'fresh@example.test', 'email_confirmation' => 'fresh@example.test'];
        config(['services.hero.work_enabled' => false, 'services.registration_mail.enabled' => false]);
        $saved = $attempt();
        $this->post('/registrations', $saved + $answers)->assertStatus(303);
        $stale = $attempt();
        $this->post('/registrations', $stale + ['first_name' => 'Previous'])->assertSessionHasErrors('email');
        config(['services.hero.work_enabled' => true, 'services.registration_mail.enabled' => true]);
        $fresh = $attempt();
        $this->assertNotSame($stale['submission_attempt_id'], $fresh['submission_attempt_id']);
        $this->post('/registrations', $stale + $answers)->assertStatus(419);
        $this->post('/registrations', $saved + $answers)->assertStatus(303);
        $this->assertDatabaseEmpty('registration_responses');
        $bad = ['email' => 'river@localhost', 'email_confirmation' => 'river@localhost'];
        $this->post('/registrations', $fresh + $bad + $answers)->assertSessionHasErrors('email');
        $this->assertDatabaseCount('registrations', 1);
        $this->post('/registrations', $fresh + $answers)->assertStatus(303);
        config(['services.registration_mail.enabled' => false, 'services.hero.work_enabled' => false]);
        $this->post('/registrations', $fresh + $answers)->assertStatus(303);
        $this->assertDatabaseCount('registrations', 2);
        $this->assertDatabaseCount('registration_messages', 1);
        Http::assertNothingSent();
    }

    public function test_incompatible_old_recipient_can_be_held_and_cancelled_without_transport(): void
    {
        foreach (['worker', 'sweep'] as $case) {
            $work = $this->submit($case.'@example.test');
            $bad = $case.'@localhost';
            DB::table('registrations')->where('id', $work->registration_id)->update(['email' => $bad]);
            $work->forceFill(['hero_state' => 'complete', 'hero_payload' => ['email_address' => $bad] + $work->hero_payload])->save();
            if ($case === 'worker') {
                SendRegistrationMessage::dispatchSync($work->id);
            } else {
                $this->artisan('responses:recover')->assertSuccessful();
            }
            $message = RegistrationMessage::where('response_id', $work->id)->sole();
            $this->assertSame('held', $message->state);
            $this->assertNull($work->refresh()->settled_at);
            $officer = $this->recoveryOfficer();
            $this->actingAs($officer)->get('/admin/hero-recovery')->assertSee('unsupported recipient address')->assertDontSee($bad);
            $this->post(route('admin.hero-recovery.cancel-unsent', $message), ['confirmed' => 'on'])->assertRedirect();
            $this->assertSame($officer->id, $message->refresh()->cancelled_by);
            $this->assertNotNull($work->refresh()->settled_at);
        }
        $this->assertDatabaseEmpty('registration_message_attempts');
        Http::assertNothingSent();
    }

    public function test_cutover_keeps_generic_receipt_and_durable_work_through_partial_configuration(): void
    {
        $this->graph();
        config(['services.registration_mail.enabled' => false]);
        $this->get('/')->assertOk()->assertDontSee('bonus XP');
        $this->get(route('registrations.thank-you'))->assertDontSee('Check your email');
        $this->getJson(route('registrations.newsletter-receipt'))->assertOk();
        $this->assertFalse(RegistrationResponse::captureEnabled());

        config(['services.registration_mail.enabled' => true, 'services.registration_mail.transport' => 'smtp',
            'services.hero.base_url' => RegistrationResponse::LOCAL_HERO, 'services.hero.work_enabled' => false,
            'services.registration_mail.graph.client_secret' => null, 'services.mailchimp.enabled' => true]);
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
        $form = $this->get('/')->assertOk()->assertSee('bonus XP')->assertSee('Participation is entirely optional.')
            ->assertSee('https://hero.tabletopgaymers.org/')->assertSee("We'll send you an email", false);
        $invalid = [
            '_token' => session()->token(), 'submission_attempt_id' => $form->viewData('attemptId'),
            'submission_attempt_signature' => $form->viewData('attemptSignature'),
            'giveaway_shown' => $form->viewData('giveawayShown'), 'first_name' => 'Test', 'last_name' => 'Example',
            'email' => 'river@localhost', 'email_confirmation' => 'river@localhost',
        ];
        $this->post('/registrations', $invalid)->assertSessionHasErrors('email');
        $this->assertDatabaseEmpty('registrations');
        $this->post('/registrations', [
            '_token' => session()->token(), 'submission_attempt_id' => $form->viewData('attemptId'),
            'submission_attempt_signature' => $form->viewData('attemptSignature'),
            'giveaway_shown' => $form->viewData('giveawayShown'), 'newsletter' => '1',
            'first_name' => 'River', 'last_name' => 'Example', 'email' => 'river@example.test',
            'email_confirmation' => 'river@example.test',
        ])->assertStatus(303)->assertRedirect(route('registrations.thank-you'));
        $this->assertNull(session('newsletter_receipts'));
        $this->getJson(route('registrations.newsletter-receipt'))->assertNotFound();
        $page = $this->get(route('registrations.thank-you'))->assertOk()->assertSee('Check your email')
            ->assertDontSee('newsletter-confirmation')->assertDontSee('newsletter-receipt');
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $work = RegistrationResponse::sole();
        $this->assertSame('graph', $work->transport);
        $this->assertSame('https://hero.tabletopgaymers.org', $work->hero_target);
        $this->assertDatabaseHas('newsletter_syncs', ['response_mode' => true]);
        $this->assertDatabaseHas('registration_messages', ['response_id' => $work->id, 'state' => 'waiting']);
        $this->travel(5)->minutes();
        SendRegistrationMessage::dispatchSync($work->id);
        ResolveHeroRegistration::dispatchSync($work->id);
        config(['services.hero.work_enabled' => true, 'services.hero.base_url' => $work->hero_target,
            'services.registration_mail.transport' => 'graph', 'services.hero.api_key' => null]);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertDatabaseEmpty('registration_message_attempts');
        Http::assertNothingSent();
        $this->graph();
        $this->assertSame($page->getContent(), $this->get(route('registrations.thank-you'))->getContent());
        $this->fakeGraph(Http::response(status: 202));
        $this->artisan('responses:recover')->assertSuccessful();
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame('accepted', RegistrationMessage::sole()->state);
        $this->assertTrue(RegistrationMessage::sole()->fallback);
        Http::assertSentCount(2);
    }

    private function fakeGraph($send): void
    {
        Http::fake([
            'https://login.microsoftonline.com/*/oauth2/v2.0/token' => Http::response(['access_token' => 'fake']),
            'https://graph.microsoft.com/v1.0/users/hero%40tabletopgaymers.org/sendMail' => $send,
        ]);
    }

    public function test_graph_uses_only_enrolled_recipient_rechecks_pair_and_respects_throttle(): void
    {
        $this->graph();
        $work = $this->submit();
        $this->travel(5)->minutes();
        $this->fakeGraph(Http::sequence()->push([], 429, ['Retry-After' => '180'])->pushStatus(202));
        $this->app->instance('env', 'stage');
        $this->assertFalse(RegistrationResponse::captureEnabled());
        $this->artisan('responses:recover')->assertSuccessful();
        ResolveHeroRegistration::dispatchSync($work->id);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->app->instance('env', 'production');
        config(['app.url' => 'https://stage.tabletopgaymers.org']);
        $this->assertTrue(RegistrationMail::enrolled());
        SendRegistrationMessage::dispatchSync($work->id);
        ResolveHeroRegistration::dispatchSync($work->id);
        config(['app.url' => 'https://signup.tabletopgaymers.org']);
        config(['services.hero.base_url' => RegistrationResponse::LOCAL_HERO]);
        SendRegistrationMessage::dispatchSync($work->id);
        ResolveHeroRegistration::dispatchSync($work->id);
        Http::assertNothingSent();
        config(['services.hero.base_url' => $work->hero_target]);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame(now()->addSeconds(180)->timestamp, RegistrationMessage::sole()->due_at->timestamp);
        $this->assertDatabaseHas('jobs', ['available_at' => now()->addSeconds(180)->timestamp]);
        $this->travel(179)->seconds();
        SendRegistrationMessage::dispatchSync($work->id);
        Http::assertSentCount(2);
        $this->travel(1)->second();
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame('accepted', RegistrationMessage::sole()->state);
        $id = RegistrationMessageAttempt::where('outcome', 'accepted')->sole()->correlation_id;
        Http::assertSent(function (Request $request) use ($id) {
            if (! $request->hasHeader('client-request-id', $id)) {
                return false;
            }
            $message = $request['message'];
            $this->assertSame([['emailAddress' => ['address' => 'river@example.test']]], $message['toRecipients']);
            $this->assertSame('hero@tabletopgaymers.org', $message['from']['emailAddress']['address']);
            $this->assertSame('Tabletop Gaymers Hero', $message['from']['emailAddress']['name']);
            $this->assertSame([$message['from']], $message['replyTo']);
            $this->assertSame($id.'@tabletopgaymers.org', $message['internetMessageHeaders'][0]['value']);
            $this->assertArrayNotHasKey('bccRecipients', $message);
            $this->assertArrayNotHasKey('ccRecipients', $message);

            return true;
        });
        Http::assertSentCount(4);
        $this->assertEmpty($this->sent);
    }

    public function test_production_hero_and_graph_use_the_pinned_pair_and_fresh_link_status(): void
    {
        $this->graph();
        $work = $this->submit();
        $hero = $this->invitation();
        $hero['next_step_url'] = str_replace(RegistrationResponse::LOCAL_HERO, $work->hero_target, $hero['next_step_url']);
        $endpoint = $work->hero_target.'/api/v1/ribbon-registrations';
        Http::fake([
            $endpoint => Http::response($hero, 200, $this->headers($work)),
            $endpoint.'/link-status' => Http::response(['usable' => true], 200, $this->headers($work)),
        ]);
        $this->fakeGraph(Http::response(status: 202));
        $this->next();
        $this->next();
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->url() === $endpoint
            && $request->hasHeader('TG-Request-Id', $work->hero_request_id));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMail')
            && str_contains($request['message']['body']['content'], $hero['next_step_url']));
        $this->assertNotNull($work->refresh()->settled_at);
        $this->assertSame([], $work->hero_payload);
        $this->assertArrayNotHasKey('next_step_url', $work->hero_result);
    }

    public function test_graph_token_failure_is_safe_to_retry_but_a_delivery_rejection_is_held(): void
    {
        $this->graph();
        $work = $this->submit();
        $this->travel(5)->minutes();
        Http::fake([
            'https://login.microsoftonline.com/*/oauth2/v2.0/token' => Http::sequence()
                ->push([], 503, ['Retry-After' => now()->addMinutes(2)->toRfc7231String()])
                ->push(['access_token' => 'fake']),
            'https://graph.microsoft.com/v1.0/users/hero%40tabletopgaymers.org/sendMail' => Http::response(status: 403),
        ]);
        SendRegistrationMessage::dispatchSync($work->id);
        Http::assertSentCount(1);
        $this->assertSame(now()->addMinutes(2)->timestamp, RegistrationMessage::sole()->due_at->timestamp);
        $this->travel(2)->minutes();
        SendRegistrationMessage::dispatchSync($work->id);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame('held', RegistrationMessage::sole()->state);
        Http::assertSentCount(3);
    }

    public function test_graph_send_timeout_is_uncertain_and_never_requeued(): void
    {
        $this->graph();
        $work = $this->submit();
        $this->travel(5)->minutes();
        $this->fakeGraph(Http::failedConnection());
        SendRegistrationMessage::dispatchSync($work->id);
        $this->artisan('responses:recover')->assertSuccessful();
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame('uncertain', RegistrationMessageAttempt::sole()->outcome);
        $this->assertSame('uncertain', RegistrationMessage::sole()->state);
        $this->assertNull($work->refresh()->settled_at);
        $this->actingAs($this->recoveryOfficer())->get('/admin/hero-recovery')->assertOk()
            ->assertSee('x-signup-correlation')->assertSee(RegistrationMessageAttempt::sole()->correlation_id)
            ->assertDontSee($work->hero_request_id);
    }

    public function test_missing_key_keeps_private_receipt_deadline_and_resumes_the_original_request(): void
    {
        $this->withoutVite();
        config(['services.hero.api_key' => null, 'services.mailchimp.enabled' => true]);
        $form = $this->get('/')->assertOk();
        $this->post('/registrations', [
            'submission_attempt_id' => $form->viewData('attemptId'),
            'submission_attempt_signature' => $form->viewData('attemptSignature'),
            'giveaway_shown' => $form->viewData('giveawayShown'),
            'first_name' => 'River', 'last_name' => 'Example', 'newsletter' => '1',
            'email' => 'river@example.test', 'email_confirmation' => 'river@example.test',
        ])->assertStatus(303)->assertRedirect(route('registrations.thank-you'));
        $this->assertNull(session('newsletter_receipts'));
        $this->get(route('registrations.thank-you'))->assertOk()->assertDontSee('newsletter-confirmation');
        $this->getJson(route('registrations.newsletter-receipt'))->assertNotFound();
        $work = RegistrationResponse::sole();
        $this->next();
        $this->travel(299)->seconds();
        $this->assertNull(Queue::connection('database')->pop('registration-responses'));
        $this->travel(1)->seconds();
        $this->next();
        $this->next();
        Http::assertNothingSent();
        $this->assertSame(0, $work->refresh()->hero_attempts);
        $this->assertTrue(RegistrationMessage::sole()->fallback);
        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('XP', $this->sent[0]->getHtmlBody());

        config(['services.hero.api_key' => 'synthetic']);
        Http::fake([self::HERO => Http::response(['hero_status' => 'registration_complete', 'xp_status' => 'recorded',
            'next_step_url' => null, 'next_step_expires_at' => null], 200, $this->headers($work))]);
        $this->travel(5)->minutes();
        $this->next();
        $this->next();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('TG-Request-Id', $work->hero_request_id)
            && $r->data() === $work->hero_payload);
        $this->assertSame('complete', $work->refresh()->hero_state);
        $this->assertCount(1, $this->sent);
    }

    public function test_five_minute_wake_is_independent_and_only_accepted_fallback_can_trigger_follow_up(): void
    {
        $work = $this->submit();
        $hero = $this->invitation();
        Http::fake([
            self::HERO => Http::response([], 503, ['Retry-After' => '901']),
            self::HERO.'/link-status' => Http::response(['usable' => true], 200, $this->headers($work)),
        ]);
        $this->next();
        $this->travel(299)->seconds();
        $this->assertNull(Queue::connection('database')->pop('registration-responses'));
        $this->onSend = function () use ($work, $hero) {
            $this->onSend = null;
            $work->forceFill(['hero_state' => 'complete', 'hero_result' => $hero])->save();
            SendRegistrationMessage::dispatchSync($work->id);
        };
        $this->travel(1)->seconds();
        $this->next();
        $this->assertCount(1, $this->sent);
        $this->assertTrue(RegistrationMessage::sole()->fallback);
        $this->assertStringNotContainsString('XP', $this->sent[0]->getHtmlBody());
        $this->next();
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertCount(2, $this->sent);
        $this->assertSame(RegistrationConfirmation::FOLLOW_UP_SUBJECT, $this->sent[1]->getSubject());
        $this->assertStringContainsString($hero['next_step_url'], $this->sent[1]->getHtmlBody());
        $this->assertStringNotContainsString('Your registration is confirmed', $this->sent[1]->getHtmlBody());
        $this->assertSame(2, RegistrationMessageAttempt::where('outcome', 'accepted')->count());
        Http::assertSentCount(2);
    }

    public function test_live_result_before_claim_wins_and_temporary_rejection_rechecks_the_link(): void
    {
        $work = $this->submit();
        $hero = $this->invitation();
        Http::fake([
            self::HERO => Http::response($hero, 200, $this->headers($work)),
            self::HERO.'/link-status' => Http::response(['usable' => true], 200, $this->headers($work)),
        ]);
        $this->travel(301)->seconds();
        $this->next();
        $this->onSend = function () {
            $this->onSend = null;
            throw new UnexpectedResponseException('Temporary rejection', 451);
        };
        $this->next();
        $this->next();
        $this->assertCount(1, $this->sent);
        $this->travel(15)->seconds();
        $this->next();
        $this->assertSame(['temporary', 'accepted'], RegistrationMessageAttempt::orderBy('id')->pluck('outcome')->all());
        $this->assertFalse(RegistrationMessage::sole()->fallback);
        $email = $this->sent[1];
        $this->assertSame('Your Ribbon is Registered!', $email->getSubject());
        $this->assertSame('<'.RegistrationMessageAttempt::latest('id')->first()->correlation_id.'@tabletopgaymers.org>',
            $email->getHeaders()->get('Message-ID')->getBodyAsString());
        $this->assertCount(1, $email->getTo());
        $this->assertSame('river@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame('hero@tabletopgaymers.org', $email->getFrom()[0]->getAddress());
        $this->assertSame('Tabletop Gaymers Hero', $email->getFrom()[0]->getName());
        $this->assertSame('hero@tabletopgaymers.org', $email->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString($hero['next_step_url'], $email->getHtmlBody());
        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->url() === self::HERO.'/link-status'
            && $r->body() === '{}' && $r->hasHeader('TG-Request-Id', $work->hero_request_id)));
    }

    public function test_newsletter_retry_is_ready_without_waiting_for_the_next_lookup(): void
    {
        config(['services.mailchimp' => [
            'enabled' => true, 'api_key' => 'synthetic', 'server_prefix' => 'us1',
            'audience_id' => 'testid', 'audience_name' => 'Test', 'first_name_tag' => 'FNAME', 'last_name_tag' => 'LNAME',
        ]]);
        $work = $this->submit(optIn: true);
        Http::fake([
            self::HERO => Http::response(['hero_status' => 'registration_complete', 'xp_status' => 'recorded',
                'next_step_url' => null, 'next_step_expires_at' => null], 200, $this->headers($work)),
            'https://us1.api.mailchimp.com/3.0/*' => Http::response([], 503),
        ]);
        $this->next();
        $this->next();
        $this->assertEmpty($this->sent);
        Queue::connection('database')->pop()->fire();
        $this->next();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('We’ll try again', $this->sent[0]->getHtmlBody());
        $this->assertStringContainsString('ribbon bonus credit', $this->sent[0]->getHtmlBody());
    }

    public function test_status_throttle_does_not_delay_fallback_or_repeat_the_award(): void
    {
        $work = $this->submit();
        $hero = $this->invitation();
        Http::fake([
            self::HERO => Http::response($hero, 200, $this->headers($work)),
            self::HERO.'/link-status' => Http::sequence()->push([], 429, ['Retry-After' => '450'])
                ->push(['usable' => true], 200, $this->headers($work)),
        ]);
        $this->next();
        $this->next();
        $this->assertEmpty($this->sent);
        $this->travel(300)->seconds();
        $this->next();
        $this->next();
        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('/invitations/', $this->sent[0]->getHtmlBody());
        Http::assertSentCount(2);
        $this->travel(150)->seconds();
        $this->next();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString($hero['next_step_url'], $this->sent[1]->getHtmlBody());
        Http::assertSentCount(3);
    }

    public function test_false_expired_and_past_budget_links_are_withheld(): void
    {
        $false = $this->submit();
        $expired = $this->submit();
        $overBudget = $this->submit();
        $hero = $this->invitation();
        Http::fake([
            self::HERO => Http::sequence()->push($hero, 200, $this->headers($false))
                ->push(['next_step_expires_at' => now()->toISOString()] + $hero, 200, $this->headers($expired))
                ->push($hero, 200, $this->headers($overBudget)),
            self::HERO.'/link-status' => Http::sequence()->push(['usable' => false], 200, $this->headers($false))
                ->push([], 503, ['Retry-After' => '86400']),
        ]);
        for ($i = 0; $i < 6; $i++) {
            $this->next();
        }
        $this->travel(300)->seconds();
        foreach ([$false, $expired, $overBudget] as $work) {
            $this->next();
            SendRegistrationMessage::dispatchSync($work->id);
        }
        $this->assertCount(3, $this->sent);
        foreach ($this->sent as $email) {
            $this->assertStringNotContainsString('/invitations/', $email->getHtmlBody());
            $this->assertStringNotContainsString('XP', $email->getHtmlBody());
        }
        $this->assertSame(3, RegistrationMessage::where('link_held', true)->where('state', 'accepted')->count());
        Http::assertSentCount(5);
    }

    public function test_timeout_and_expired_handoff_claim_block_both_messages(): void
    {
        $work = $this->submit();
        $this->travel(5)->minutes();
        $this->onSend = fn () => throw new \RuntimeException('Simulated timeout');
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertSame('uncertain', RegistrationMessage::sole()->state);
        $work->forceFill(['hero_state' => 'complete', 'hero_result' => $this->invitation()])->save();
        SendRegistrationMessage::dispatchSync($work->id);
        $message = RegistrationMessage::sole();
        $message->update(['state' => 'sending', 'claim_until' => now()->addSeconds(45)]);
        $message->attempts()->update(['outcome' => 'sending']);
        $queue = Queue::connection('database');
        $queue->pop('registration-responses'); // Leave the unrelated Hero request reserved.
        $early = $queue->pop('registration-responses');
        $early->fire();
        $this->assertTrue($early->isReleased());
        $this->travel(45)->seconds();
        $this->next();
        $this->assertSame('uncertain', $message->refresh()->state);
        $this->assertSame('uncertain', RegistrationMessageAttempt::sole()->outcome);
        $this->assertCount(1, $this->sent);
        Http::assertNothingSent();
    }

    public function test_delivery_requires_original_synthetic_recipient_local_capture_and_explicit_enrollment(): void
    {
        config(['services.registration_mail.enabled' => false]);
        $old = $this->submit();
        $this->assertDatabaseEmpty('registration_messages');
        config(['services.registration_mail.enabled' => true]);
        $work = $this->submit();
        try {
            $this->submit('person@example.org');
            $this->fail('Non-synthetic rehearsal enrollment accepted');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('email', $error->errors());
        }
        $this->assertFalse(RegistrationMail::permits($work, 'person@example.org'));
        $this->travel(5)->minutes();
        SendRegistrationMessage::dispatchSync($old->id);
        foreach (['username' => '', 'password' => '', 'host' => 'elsewhere.test', 'scheme' => 'smtp',
            'port' => 25, 'url' => 'smtp://elsewhere.test'] as $key => $bad) {
            $setting = 'mail.mailers.smtp.'.$key;
            $before = config($setting);
            config([$setting => $bad]);
            SendRegistrationMessage::dispatchSync($work->id);
            config([$setting => $before]);
        }
        $this->app->instance('env', 'stage');
        SendRegistrationMessage::dispatchSync($work->id);
        $this->app->instance('env', 'testing');
        $this->assertEmpty($this->sent);
        $this->assertDatabaseEmpty('registration_message_attempts');
        Http::assertNothingSent();
    }

    public function test_recovery_replaces_missing_jobs_once_and_quarantines_expired_handoffs(): void
    {
        $work = $this->submit();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 2);
        DB::table('jobs')->delete();
        $this->app->instance('env', 'stage');
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertDatabaseEmpty('jobs');
        $this->app->instance('env', 'testing');
        $this->artisan('responses:recover')->assertSuccessful();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseHas('jobs', ['available_at' => now()->addMinutes(5)->timestamp]);
        $message = RegistrationMessage::sole();
        $message->update(['state' => 'sending', 'claim_until' => now()->addSeconds(30)]);
        $attempt = $message->attempts()->create(['outcome' => 'sending', 'started_at' => now(), 'correlation_id' => Str::uuid()]);
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertSame('sending', $attempt->refresh()->outcome);
        $this->travel(31)->seconds();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertSame('uncertain', $attempt->refresh()->outcome);
        $this->assertSame('uncertain', $message->refresh()->state);
        $this->assertNull($work->refresh()->settled_at);
        Http::assertNothingSent();
        $this->assertEmpty($this->sent);
    }

    public function test_recovery_restores_immediate_successor_despite_deadline_and_respects_backoff(): void
    {
        $first = $this->submit();
        $next = $this->submit();
        DB::table('jobs')->delete();
        ResolveHeroRegistration::dispatchSync($next->id);
        $this->assertSame('waiting', $next->refresh()->hero_state);
        $this->assertDatabaseHas('jobs', ['available_at' => $next->hero_deadline->timestamp]);
        Http::fake([self::HERO => Http::sequence()
            ->push($this->invitation(), 200, $this->headers($first))
            ->push([], 429, ['Retry-After' => '450'])]);
        ResolveHeroRegistration::dispatchSync($first->id);
        $this->assertSame('pending', $next->refresh()->hero_state);
        DB::table('jobs')->where('available_at', now()->timestamp)->delete();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->artisan('responses:recover')->assertSuccessful();
        $heroJobs = DB::table('jobs')->where('payload->data->commandName', ResolveHeroRegistration::class);
        $this->assertSame(1, (clone $heroJobs)->where('available_at', now()->timestamp)->count());
        $heroJobs->where('available_at', now()->timestamp)->delete();
        ResolveHeroRegistration::dispatchSync($next->id);
        $due = now()->addSeconds(450)->timestamp;
        $this->assertSame($due, $next->refresh()->hero_due_at->timestamp);
        DB::table('jobs')->where('available_at', $due)->delete();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertDatabaseHas('jobs', ['available_at' => $due]);
        $this->assertSame(0, $heroJobs->count());
        Http::assertSentCount(2);
    }

    public function test_officer_can_cancel_only_a_never_attempted_withheld_follow_up(): void
    {
        $work = $this->submit();
        $this->travel(5)->minutes();
        SendRegistrationMessage::dispatchSync($work->id);
        $work->forceFill(['hero_state' => 'complete', 'hero_result' => $this->invitation()])->save();
        Http::fake([self::HERO.'/link-status' => Http::response(['usable' => false], 200, $this->headers($work))]);
        SendRegistrationMessage::dispatchSync($work->id);
        $follow = RegistrationMessage::where('kind', 'follow_up')->sole();
        $this->assertSame('held', $follow->state);
        $this->assertNull($work->refresh()->settled_at);
        $post = '/admin/hero-recovery/follow-ups/'.$follow->id.'/cancel';
        $input = ['confirmed' => 'on'];
        $this->actingAs(User::factory()->create())->post($post, $input)->assertForbidden();
        $officer = $this->recoveryOfficer();
        $this->actingAs($officer)->get('/admin/hero-recovery')->assertSee('Cancel unsent follow-up');
        $follow->update(['claim_until' => now()->addSeconds(10)]);
        $this->post($post, $input)->assertStatus(409);
        $follow->update(['claim_until' => null]);
        DB::beginTransaction();
        $follow->attempts()->create(['outcome' => 'uncertain', 'started_at' => now(), 'correlation_id' => Str::uuid()]);
        $this->post($post, $input)->assertStatus(409);
        $this->assertSame('held', $follow->refresh()->state);
        DB::rollBack();

        $this->post($post, $input)->assertRedirect();
        $this->post($post, $input)->assertForbidden();
        $this->assertSame($officer->id, $follow->refresh()->cancelled_by);
        $this->assertNotNull($follow->cancelled_at);
        $this->assertSame('cancelled', $follow->state);
        $this->assertFalse($follow->attempts()->exists());
        $this->assertNotNull($work->refresh()->settled_at);
        $this->assertCount(1, $this->sent);
        Http::assertSentCount(1);
    }

    private function recoveryOfficer(): User
    {
        $this->withoutVite();
        config(['services.microsoft.tenant' => $tenant = (string) Str::uuid()]);

        return User::factory()->create(['microsoft_tenant_id' => $tenant, 'microsoft_object_id' => (string) Str::uuid()]);
    }

    private function uncertainFallback(): array
    {
        $work = $this->submit();
        $this->travel(5)->minutes();
        $this->onSend = fn () => throw new \RuntimeException('Lost acknowledgement');
        SendRegistrationMessage::dispatchSync($work->id);
        $this->onSend = null;
        $attempt = RegistrationMessageAttempt::sole();
        $hero = $this->invitation();
        $work->forceFill(['hero_state' => 'complete', 'hero_result' => $hero])->save();
        $officer = $this->recoveryOfficer();
        $post = '/admin/hero-recovery/messages/'.$attempt->id;
        $decision = ['confirmed' => 'on', 'decision' => 'retry', 'correlation' => $attempt->correlation_id.'@tabletopgaymers.org'];

        return [$work, $attempt, $hero, $officer, $post, $decision];
    }

    public function test_uncertain_fallback_needs_verified_acceptance_before_one_late_follow_up(): void
    {
        [$work, $attempt, , $officer, $post, $decision] = $this->uncertainFallback();
        $decision['decision'] = 'accepted';
        $host = config('mail.mailers.smtp.host');
        config(['mail.mailers.smtp.host' => 'other.test']);
        $this->actingAs($officer)->post($post, $decision)->assertForbidden();
        $this->assertNull($attempt->refresh()->resolution);
        config(['mail.mailers.smtp.host' => $host]);
        $this->post($post, $decision)->assertRedirect();
        $this->assertNull($work->refresh()->settled_at);
        Http::fake([self::HERO.'/link-status' => Http::response(['usable' => true], 200, $this->headers($work))]);
        SendRegistrationMessage::dispatchSync($work->id);
        SendRegistrationMessage::dispatchSync($work->id);
        Http::assertSentCount(1);
        $this->assertCount(2, $this->sent);
        $this->assertSame(RegistrationConfirmation::FOLLOW_UP_SUBJECT, $this->sent[1]->getSubject());
        $this->assertNotNull($work->refresh()->settled_at);
        $this->assertArrayNotHasKey('next_step_url', $work->hero_result);
    }

    public function test_expiry_removes_link_while_uncertain_and_cancellation_retires_snapshot(): void
    {
        [$work, , , $officer, $post, $decision] = $this->uncertainFallback();
        $this->travel(3)->days();
        $this->artisan('responses:recover')->assertSuccessful();
        $this->assertArrayNotHasKey('next_step_url', $work->refresh()->hero_result);
        $this->assertNull($work->settled_at);
        $this->actingAs($officer)->post($post, ['decision' => 'cancel'] + $decision)->assertRedirect();
        $this->assertNotNull($work->refresh()->settled_at);
        $this->assertSame([], $work->hero_payload);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertCount(1, $this->sent);
        Http::assertNothingSent();
    }

    public function test_reconciled_retry_uses_latest_status_once_then_settles_and_prunes_in_order(): void
    {
        [$work, $attempt, $hero, $officer, $post, $decision] = $this->uncertainFallback();
        $this->actingAs(User::factory()->create())->post($post, $decision)->assertForbidden();
        $this->actingAs($officer)->get('/admin/hero-recovery')->assertOk()->assertSee($decision['correlation'])
            ->assertDontSee($work->hero_request_id)->assertDontSee($hero['next_step_url']);
        $this->post($post, ['correlation' => 'wrong'] + $decision)->assertStatus(409);
        $this->post($post, $decision)->assertRedirect();
        $this->post($post, $decision)->assertStatus(409);
        $this->assertSame($officer->id, $attempt->refresh()->resolved_by);
        $this->assertSame('uncertain', $attempt->outcome);
        $this->assertSame('retry', $attempt->resolution);
        Http::fake([self::HERO.'/link-status' => Http::response(['usable' => true], 200, $this->headers($work))]);
        SendRegistrationMessage::dispatchSync($work->id);
        SendRegistrationMessage::dispatchSync($work->id);
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString($hero['next_step_url'], $this->sent[1]->getHtmlBody());
        $this->assertNotNull($work->refresh()->settled_at);
        $this->assertArrayNotHasKey('next_step_url', $work->hero_result);
        $this->assertSame([], $work->hero_payload);
        Http::assertSentCount(1);

        $ids = [$work->registration_id];
        config(['retention.prune.'.$officer->id => ['registrations' => [$ids[0], $ids[0]]]]);
        $prune = app(PruneRecords::class);
        $review = $prune->review($officer, $ids, null);
        $this->assertCount(2, $review['rows']['Message attempts']);
        $attempt->forceFill(['resolved_at' => now()->addSecond()])->save();
        try {
            $prune->confirm($officer, $ids, null, $review['digest']);
            $this->fail('Stale resolution accepted');
        } catch (ValidationException) {
            $this->assertModelExists($work);
        }
        $prune->confirm($officer, $ids, null, $prune->review($officer, $ids, null)['digest']);
        foreach (['registration_message_attempts', 'registration_messages', 'registration_responses', 'registrations'] as $table) {
            $this->assertDatabaseEmpty($table);
        }
    }
}
