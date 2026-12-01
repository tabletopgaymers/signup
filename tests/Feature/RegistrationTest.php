<?php

namespace Tests\Feature;

use App\Models\Registration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.turnstile' => ['site_key' => 'site-key-for-test', 'secret_key' => 'secret-for-test']]);
        Http::preventStrayRequests();
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_qr_choice_can_be_overridden_and_a_saved_attempt_can_be_replayed(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true])]);
        $this->freezeTime();

        $form = $this->get('/?source=information-flier');
        $form->assertOk()
            ->assertSee('value="information-flier" selected', escape: false)
            ->assertSee('turnstile/v0/api.js')
            ->assertSee('class="cf-turnstile"', escape: false)
            ->assertSee('data-appearance="interaction-only"', escape: false)
            ->assertViewHas('newsletter', true);

        $attempt = $this->attemptFrom($form);
        $this->post('/registrations', [
            ...$attempt,
            ...$this->answers(),
            'source_key' => 'sponsor-token',
            'source_other_detail' => 'Ignore this because Sponsor Token was selected',
            'referral' => 'other',
            'referral_other_detail' => 'A synthetic example',
            'comments' => '<sample>',
        ])->assertStatus(303)->assertRedirectToRoute('registrations.thank-you');

        $registration = Registration::sole();
        $this->assertSame('Avery', $registration->first_name);
        $this->assertSame('Avery+Ribbon@Example.test', $registration->email);
        $this->assertSame('avery+ribbon@example.test', $registration->email_key);
        $this->assertSame('sponsor-token', $registration->source_key);
        $this->assertNull($registration->source_other_detail);
        $this->assertTrue($registration->referral_other);
        $this->assertSame('A synthetic example', $registration->referral_other_detail);
        $this->assertFalse($registration->newsletter);
        $this->assertSame('<sample>', $registration->comments);
        $this->assertSame(now('UTC')->format('Y-m-d H:i:s.u'), $registration->getRawOriginal('accepted_at'));

        Http::assertSent(fn (Request $request): bool => $request->url() === self::SITEVERIFY
            && $request['response'] === 'challenge-token');
        $this->post('/registrations', $attempt)->assertStatus(303)->assertRedirectToRoute('registrations.thank-you');
        $this->get('/registrations/thank-you')->assertOk()->assertSee('Thank you for registering!')
            ->assertDontSee('Avery')->assertDontSee('turnstile/v0/api.js');
        $this->get('/registrations/thank-you')->assertOk();
        $this->assertDatabaseCount('registrations', 1);
        Http::assertSentCount(1);

        $freshForm = $this->get('/?source=unknown')->assertOk()->assertViewHas('selectedSource', '');
        $freshAttempt = $this->attemptFrom($freshForm);
        $this->assertNotSame($attempt['submission_attempt_id'], $freshAttempt['submission_attempt_id']);
        $this->post('/registrations', [...$freshAttempt, ...$this->answers(), 'newsletter' => '1'])
            ->assertStatus(303);
        $this->assertDatabaseCount('registrations', 2);
        $this->assertTrue(Registration::latest('id')->firstOrFail()->newsletter);

        RateLimiter::increment('registrations:submit:127.0.0.1', amount: 60);
        $anotherAttempt = $this->attemptFrom($this->get('/'));
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->post('/registrations', [...$anotherAttempt, ...$this->answers()])->assertStatus(429);
        $this->post('/registrations', $attempt)->assertStatus(303);
        $this->assertDatabaseCount('registrations', 2);
        Http::assertSentCount(2);
    }

    public function test_validation_preserves_choices_and_omits_the_challenge_token(): void
    {
        Http::fake();
        $attempt = $this->attemptFrom($this->get('/?source=pin'));
        $this->post('/registrations', [
            ...$attempt,
            ...$this->answers(),
            'email_confirmation' => 'other@example.test',
            'source_key' => 'other',
            'source_other_detail' => 'A synthetic source',
        ])->assertRedirectToRoute('registrations.create')
            ->assertSessionHasErrors('email_confirmation')
            ->assertSessionMissing('_old_input.cf-turnstile-response');

        $form = $this->get('/')->assertOk()
            ->assertViewHas('newsletter', false)
            ->assertSee('value="other" selected', escape: false)
            ->assertSee('A synthetic source')
            ->assertSee('The email addresses must match.');
        $this->assertSame($attempt, $this->attemptFrom($form));
        $this->assertDatabaseCount('registrations', 0);
        Http::assertNothingSent();
    }

    public function test_rejected_or_unavailable_challenge_allows_a_fresh_token_for_the_same_attempt(): void
    {
        Http::fake([self::SITEVERIFY => Http::sequence()
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->pushStatus(503)
            ->push(['success' => true]),
        ]);

        $attempt = $this->attemptFrom($this->get('/'));
        foreach (['did not pass', 'temporarily unavailable'] as $message) {
            $this->post('/registrations', [...$attempt, ...$this->answers()])
                ->assertRedirectToRoute('registrations.create')
                ->assertSessionHasErrors('cf-turnstile-response')
                ->assertSessionMissing('_old_input.cf-turnstile-response');
            $this->get('/')->assertOk()->assertSee($message)->assertSee('value="Avery"', escape: false);
            $this->assertDatabaseCount('registrations', 0);
        }

        $this->post('/registrations', [...$attempt, ...$this->answers(), 'cf-turnstile-response' => 'fresh-token'])
            ->assertStatus(303);
        $this->assertDatabaseCount('registrations', 1);
    }

    public function test_incomplete_turnstile_configuration_blocks_new_writes_and_allows_saved_replay(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true])]);
        $savedAttempt = $this->attemptFrom($this->get('/'));
        $this->post('/registrations', [...$savedAttempt, ...$this->answers()])->assertStatus(303);
        $keys = config('services.turnstile');

        foreach (['site_key', 'secret_key'] as $missingKey) {
            config(['services.turnstile' => [...$keys, $missingKey => '', 'test_mode' => false]]);
            $form = $this->get('/')->assertOk()
                ->assertViewHas('turnstileReady', false)
                ->assertSee('The security check is temporarily unavailable.')
                ->assertSee('<button type="submit" disabled>', escape: false)
                ->assertDontSee('turnstile/v0/api.js');
            $attempt = $this->attemptFrom($form);
            $this->post('/registrations', [...$attempt, ...$this->answers()])
                ->assertRedirectToRoute('registrations.create')
                ->assertSessionHasErrors(['cf-turnstile-response' => 'The security check is temporarily unavailable. Please try again.']);
            $this->post('/registrations', $savedAttempt)->assertStatus(303);
        }

        $this->assertDatabaseCount('registrations', 1);
        Http::assertSentCount(1);
    }

    public function test_turnstile_test_mode_accepts_new_submissions_without_a_challenge(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => false])]);
        config(['services.turnstile.test_mode' => true]);
        $answers = $this->answers();
        unset($answers['cf-turnstile-response']);

        foreach ([true, false] as $hasKeys) {
            if (! $hasKeys) {
                config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);
            }

            $form = $this->get('/')->assertOk()
                ->assertDontSee('turnstile/v0/api.js')
                ->assertDontSee('class="cf-turnstile"', escape: false)
                ->assertDontSee('The security check is temporarily unavailable.')
                ->assertDontSee('<button type="submit" disabled>', escape: false)
                ->assertSee('Register my ribbon');
            $this->post('/registrations', [...$this->attemptFrom($form), ...$answers])
                ->assertStatus(303)->assertRedirectToRoute('registrations.thank-you');
        }

        $this->assertDatabaseCount('registrations', 2);
        Http::assertNothingSent();
    }

    public function test_attempt_signature_is_bound_to_the_issuing_session(): void
    {
        Http::fake();
        $attempt = $this->attemptFrom($this->get('/'));

        session()->regenerate();
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/registrations', [...$attempt, ...$this->answers()])->assertStatus(419);
        $this->assertDatabaseCount('registrations', 0);
        Http::assertNothingSent();
    }

    private function attemptFrom(TestResponse $form): array
    {
        return [
            'submission_attempt_id' => $form->viewData('attemptId'),
            'submission_attempt_signature' => $form->viewData('attemptSignature'),
            'giveaway_shown' => $form->viewData('giveawayShown'),
        ];
    }

    private function answers(): array
    {
        return [
            'first_name' => ' Avery ',
            'last_name' => 'Exampleson',
            'email' => ' Avery+Ribbon@Example.test ',
            'email_confirmation' => 'avery+ribbon@example.test',
            'cf-turnstile-response' => 'challenge-token',
        ];
    }
}
