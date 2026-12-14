<?php

namespace Tests\Feature;

use App\Actions\SubmitRegistration;
use App\Jobs\SendRegistrationMessage;
use App\Models\RegistrationMessage;
use App\Models\RegistrationMessageAttempt;
use App\Models\RegistrationResponse;
use App\Services\RegistrationMail;
use App\Support\RegistrationConfirmation;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
        $outside = $this->submit('person@example.org');
        $this->travel(5)->minutes();
        SendRegistrationMessage::dispatchSync($old->id);
        SendRegistrationMessage::dispatchSync($outside->id);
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
}
