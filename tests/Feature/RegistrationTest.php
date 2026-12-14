<?php

namespace Tests\Feature;

use App\Actions\SaveEvent;
use App\Models\Registration;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\StageRehearsal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
        $this->freezeTime();

        $form = $this->get('/?source=information-flier');
        $form->assertOk()
            ->assertSee('value="information-flier" selected', escape: false)
            ->assertSee('turnstile/v0/api.js')
            ->assertSee('class="cf-turnstile"', escape: false)
            ->assertSee('data-action="register"', escape: false)
            ->assertSee('data-size="flexible"', escape: false)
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

    public function test_only_a_verified_registration_action_on_the_expected_host_allows_writes(): void
    {
        $this->app->instance('env', 'development');
        config([
            'app.url' => 'https://signup.example.test',
            'services.turnstile.test_mode' => false,
            'services.mailchimp' => ['enabled' => true, 'audience_id' => 'testid', 'server_prefix' => 'us1'],
        ]);
        $date = now('UTC')->toDateString();
        $event = app(SaveEvent::class)->handle(null, [
            'name' => 'Action fixture', 'start_date' => $date, 'stop_date' => $date,
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
        $valid = ['success' => true, 'hostname' => 'signup.example.test', 'action' => 'register'];
        $rejections = [
            ['success' => true, 'hostname' => 'signup.example.test'],
            [...$valid, 'action' => ['register']],
            [...$valid, 'action' => 'login'],
            [...$valid, 'action' => 'Register'],
            [...$valid, 'success' => false, 'error-codes' => ['invalid-input-response']],
            [...$valid, 'hostname' => 'other.example.test'],
        ];
        $sequence = Http::sequence();
        foreach ($rejections as $result) {
            $sequence->push($result);
        }
        Http::fake([self::SITEVERIFY => $sequence->push($valid)]);

        $answers = [
            ...$this->attemptFrom($this->get('/')), ...$this->answers(), '_token' => session()->token(),
            'giveaway_choice' => (string) $event->id, 'newsletter' => '1', 'action' => 'register',
        ];
        $tables = ['registrations', 'giveaway_entries', 'newsletter_syncs', 'jobs'];
        foreach ($rejections as $index => $result) {
            $this->post('/registrations', [...$answers, 'cf-turnstile-response' => 'invalid-'.$index])
                ->assertRedirectToRoute('registrations.create')
                ->assertSessionHasErrors('cf-turnstile-response');
            foreach ($tables as $table) {
                $this->assertDatabaseEmpty($table);
            }
        }

        $this->post('/registrations', $answers)->assertStatus(303)->assertRedirectContains('/registrations/thank-you?receipt=');
        foreach ($tables as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        Http::assertSentCount(count($rejections) + 1);
    }

    public function test_rejected_or_unavailable_challenge_allows_a_fresh_token_for_the_same_attempt(): void
    {
        Http::fake([self::SITEVERIFY => Http::sequence()
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->pushStatus(503)
            ->push(['success' => true, 'action' => 'register']),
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
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register'])]);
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

    public function test_stage_requires_siteverify_and_records_consent_without_provider_work_despite_stale_flags(): void
    {
        $this->app->instance('env', 'stage');
        config([
            'app.url' => 'https://stage.example.test',
            'services.turnstile.test_mode' => true,
            'services.microsoft.test_mode' => true,
            'services.mailchimp.enabled' => true,
            'services.registration_mail.enabled' => true,
            'services.registration_mail.transport' => 'graph',
            'services.hero.work_enabled' => true,
            'services.hero.enabled' => true,
            'services.hero.base_url' => 'https://hero.tabletopgaymers.org',
            'services.hero.api_key' => 'synthetic',
        ]);
        (new AppServiceProvider($this->app))->register();
        $this->assertTrue(config('services.turnstile.test_mode'));
        $this->assertFalse(config('services.mailchimp.enabled'));
        Mail::fake();
        Http::fake([self::SITEVERIFY => Http::sequence()
            ->push(['success' => false])
            ->push(['success' => true, 'hostname' => 'stage.example.test', 'action' => 'register'])
            ->push(['success' => false])
            ->push(['success' => true, 'hostname' => 'stage.example.test', 'action' => 'register']),
        ]);

        foreach ([null, str_repeat('a', 32)] as $index => $preparation) {
            config(['release.preparation_id' => $preparation]);
            $this->assertDatabaseEmpty('registration_responses');
            $this->get('/mstest')->assertNotFound();
            $this->post('/mstest', ['email' => 'fixture@tabletopgaymers.org'])->assertNotFound();
            $form = $this->get('/')->assertOk()->assertSee('turnstile/v0/api.js')
                ->assertSee('data-action="register"', escape: false);
            $answers = [...$this->attemptFrom($form), ...$this->answers(), 'newsletter' => '1'];
            $this->post('/registrations', $answers)->assertStatus(419);
            $answers['_token'] = session()->token();
            unset($answers['cf-turnstile-response']);
            $this->post('/registrations', $answers)->assertSessionHasErrors('cf-turnstile-response');
            Http::assertSentCount(2 * $index);
            $this->post('/registrations', $answers + ['cf-turnstile-response' => 'rejected'])
                ->assertSessionHasErrors('cf-turnstile-response');
            $this->assertDatabaseCount('registrations', $index);
            $this->post('/registrations', $answers + ['cf-turnstile-response' => 'accepted'])
                ->assertStatus(303)->assertRedirectToRoute('registrations.thank-you');
            $this->assertDatabaseHas('registrations', [
                'submission_attempt_id' => $answers['submission_attempt_id'], 'newsletter' => true,
            ]);
        }

        Http::assertSentCount(4);
        $this->assertDatabaseEmpty('newsletter_syncs');
        $this->assertDatabaseEmpty('jobs');
        Mail::assertNothingOutgoing();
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

    public function test_stage_browser_exception_preserves_the_form_and_records_each_exact_case_once_without_providers(): void
    {
        Http::fake();
        $this->actingAs($this->stageAdministrator());
        $this->partialMock(StageRehearsal::class)->shouldReceive('connectedStageWriter')->andReturn(true);
        $date = now('UTC')->toDateString();
        $event = app(SaveEvent::class)->handle(null, [
            'name' => StageRehearsal::slug('overlap'), 'start_date' => $date, 'stop_date' => $date,
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
        $form = $this->get('/')->assertOk()->assertSee('turnstile/v0/api.js')
            ->assertSee('data-appearance="interaction-only"', escape: false);
        $attempt = $this->attemptFrom($form) + ['_token' => session()->token()];
        $answers = $this->stageBrowserAnswers(3) + ['cf-turnstile-response' => 'unused-provider-token'];
        $this->post('/registrations', [...$attempt, ...$answers, 'giveaway_choice' => '0'])
            ->assertSessionHasErrors('giveaway_answer');
        $this->post('/registrations', [...$attempt, ...$answers, 'giveaway_choice' => (string) $event->id])
            ->assertStatus(303)->assertRedirectToRoute('registrations.thank-you');
        $this->assertDatabaseHas('registrations', [
            'email' => $answers['email'], 'comments' => $answers['comments'], 'newsletter' => true, 'selected_event_id' => $event->id,
        ]);
        $this->assertSame(1, $event->giveawayEntries()->count());
        $this->post('/registrations', $attempt)->assertStatus(303);
        $fresh = $this->attemptFrom($this->get('/')) + ['_token' => session()->token()];
        $this->assertNotSame($attempt['submission_attempt_id'], $fresh['submission_attempt_id']);
        $this->post('/registrations', [...$fresh, ...$answers, 'giveaway_choice' => (string) $event->id])
            ->assertSessionHasErrors('email');
        $declined = $this->stageBrowserAnswers(36);
        $this->post('/registrations', [...$fresh, ...$declined, 'giveaway_choice' => '0'])->assertStatus(303);
        $this->assertDatabaseHas('registrations', ['email' => $declined['email'], 'selected_event_id' => null, 'giveaway_answer' => false]);
        $this->assertDatabaseCount('registrations', 2);
        $this->assertDatabaseEmpty('newsletter_syncs');
        $this->assertDatabaseEmpty('jobs');
        Http::assertNothingSent();
    }

    public function test_stage_browser_exception_requires_the_fixed_session_and_exact_scope(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register', 'hostname' => 'stage.example.test'])]);
        $admin = $this->stageAdministrator();
        $answers = $this->stageBrowserAnswers(36);
        $attempt = $this->attemptFrom($this->get('/')) + ['_token' => session()->token()];
        $this->post('/registrations', [...$attempt, ...$answers])->assertSessionHasErrors('cf-turnstile-response');
        $manager = User::factory()->create([
            'microsoft_tenant_id' => $admin->microsoft_tenant_id, 'microsoft_object_id' => (string) Str::uuid(), 'is_convention_manager' => true,
        ]);
        $this->actingAs($manager);
        $this->post('/registrations', [...$attempt, ...$answers])->assertSessionHasErrors('cf-turnstile-response');
        $this->actingAs($admin);
        foreach ([
            'stage-rehearsal.browser_turnstile_bypass' => false,
            'stage-rehearsal.run' => 'different-run',
            'stage-rehearsal.reservation' => 'different-reservation',
            'services.mailchimp.enabled' => true,
        ] as $setting => $value) {
            $original = config($setting);
            config([$setting => $value]);
            $this->post('/registrations', [...$attempt, ...$answers])->assertSessionHasErrors('cf-turnstile-response');
            config([$setting => $original]);
        }
        $this->app->instance('env', 'development');
        $this->post('/registrations', [...$attempt, ...$answers])->assertSessionHasErrors('cf-turnstile-response');
        $this->app->instance('env', 'stage');
        foreach ([$this->stageBrowserAnswers(2), $this->stageBrowserAnswers(37), [...$answers, 'comments' => 'signup-dec08-live-browser-35']] as $outside) {
            $this->post('/registrations', [...$attempt, ...$outside])->assertSessionHasErrors('cf-turnstile-response');
        }
        $this->post('/registrations', [...$attempt, ...$answers])->assertSessionHasErrors([
            'cf-turnstile-response' => 'The security check is temporarily unavailable. Please try again.',
        ]);
        $this->assertDatabaseEmpty('registrations');
        Http::assertNothingSent();

        $this->post('/registrations', [...$attempt, ...$this->answers()])->assertStatus(303);
        Http::assertSentCount(1);
    }

    public function test_stage_browser_reservation_blocks_native_preemption_and_normalized_duplicate(): void
    {
        Http::fake([self::SITEVERIFY => Http::response(['success' => true, 'action' => 'register', 'hostname' => 'stage.example.test'])]);
        $admin = $this->stageAdministrator();
        $this->partialMock(StageRehearsal::class)->shouldReceive('connectedStageWriter')->andReturn(true);
        $date = now('UTC')->toDateString();
        $event = app(SaveEvent::class)->handle(null, [
            'name' => StageRehearsal::slug('overlap'), 'start_date' => $date, 'stop_date' => $date,
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
        $attempt = $this->attemptFrom($this->get('/')) + ['_token' => session()->token()];
        $answers = $this->stageBrowserAnswers(3) + ['giveaway_choice' => (string) $event->id];
        $native = [...$answers, 'email' => strtoupper($answers['email']), 'cf-turnstile-response' => 'valid-native-token'];

        $this->post('/registrations', [...$attempt, ...$native])->assertSessionHasErrors('email');
        $this->assertDatabaseEmpty('registrations');
        Http::assertNothingSent();

        $this->actingAs($admin);
        $this->post('/registrations', [...$attempt, ...$native, 'comments' => 'wrong marker'])->assertSessionHasErrors('email');
        $this->post('/registrations', [...$attempt, ...$answers])->assertStatus(303);
        $caseTwoAttempt = $this->attemptFrom($this->get('/')) + ['_token' => session()->token()];
        $caseTwo = $this->stageBrowserAnswers(2) + ['giveaway_choice' => (string) $event->id];
        $this->post('/registrations', [...$caseTwoAttempt, ...$caseTwo])->assertSessionHasErrors('cf-turnstile-response');
        $this->post('/registrations', [...$caseTwoAttempt, ...$caseTwo, 'cf-turnstile-response' => 'valid-case-two'])->assertStatus(303);

        config([
            'stage-rehearsal.browser_turnstile_bypass' => false,
            'stage-rehearsal.capture_enabled' => true,
            'winner-mail.transport' => 'smtp',
        ]);
        $fresh = $this->attemptFrom($this->get('/')) + ['_token' => session()->token()];
        $this->assertNotSame($attempt['submission_attempt_id'], $fresh['submission_attempt_id']);
        $this->post('/registrations', [...$fresh, ...$answers])->assertSessionHasErrors('cf-turnstile-response');
        $this->post('/registrations', [...$fresh, ...$native])->assertSessionHasErrors([
            'email' => 'This rehearsal address has already registered.',
        ]);
        $this->post('/registrations', [...$fresh, ...$caseTwo, 'cf-turnstile-response' => 'valid-case-two-duplicate'])
            ->assertSessionHasErrors(['email' => 'This rehearsal address has already registered.']);
        $this->post('/registrations', $attempt)->assertStatus(303);
        $this->post('/registrations', $caseTwoAttempt)->assertStatus(303);
        $this->assertDatabaseCount('registrations', 2);
        $this->assertSame(2, $event->giveawayEntries()->count());
        Http::assertSentCount(3);
    }

    private function stageAdministrator(): User
    {
        $this->app->instance('env', 'stage');
        $tenant = (string) Str::uuid();
        $object = (string) Str::uuid();
        config([
            'app.url' => 'https://stage.example.test',
            'services.microsoft.tenant' => $tenant,
            'services.microsoft.bootstrap_tenant_id' => $tenant,
            'services.microsoft.bootstrap_object_id' => $object,
            'services.turnstile.test_mode' => false,
            'services.mailchimp.enabled' => false,
            'winner-mail.transport' => 'disabled',
            'stage-rehearsal.capture_enabled' => false,
            'stage-rehearsal.run' => 'signup-dec08-live',
            'stage-rehearsal.reservation' => 'b66a1b46e7b09fd4addc16a9aa0fd0c9',
            'stage-rehearsal.browser_turnstile_bypass' => true,
        ]);

        return User::factory()->create(['microsoft_tenant_id' => $tenant, 'microsoft_object_id' => $object]);
    }

    private function stageBrowserAnswers(int $number): array
    {
        $suffix = sprintf('%02d', $number);
        $email = 'browser-'.$suffix.'@signup-dec08-live.signup-rehearsal.test';

        return [
            'first_name' => 'Stage', 'last_name' => 'Browser '.$suffix,
            'email' => $email, 'email_confirmation' => $email,
            'comments' => 'signup-dec08-live-browser-'.$suffix, 'newsletter' => '1',
        ];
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
