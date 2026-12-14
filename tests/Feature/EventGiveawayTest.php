<?php

namespace Tests\Feature;

use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\EventWindow;
use App\Support\RegistrationConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EventGiveawayTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'services.microsoft.tenant' => self::TENANT,
            'services.turnstile' => ['site_key' => 'site-key-for-test', 'secret_key' => 'secret-for-test'],
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true, 'action' => 'register'])]);
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_event_management_requires_manager_access_and_keeps_the_referral_slug_stable(): void
    {
        $input = $this->eventInput('Spring Gathering', '2026-03-08', '2026-03-08', true, 'America/Chicago')
            + ['location' => 'Chicago, Illinois'];
        $this->get('/admin/events')->assertRedirectToRoute('login');

        $officer = User::factory()->create([
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => (string) Str::uuid(),
        ]);
        $this->actingAs($officer)->get('/admin/events/create')->assertForbidden();
        $this->post('/admin/events', $input)->assertForbidden();
        $this->assertDatabaseEmpty('events');

        $officer->forceFill(['is_convention_manager' => true])->save();
        $this->get('/admin/events/create')->assertOk()->assertSee('Create event');
        $this->post('/admin/events', [...$input, 'timezone' => '+01:00'])->assertSessionHasErrors('timezone');
        $this->post('/admin/events', [...$input, 'location' => str_repeat('x', 151)])->assertSessionHasErrors('location');
        $this->post('/admin/events', $input)->assertStatus(303);
        $event = Event::sole();

        $this->assertSame('spring-gathering', $event->slug);
        $this->assertSame('Chicago, Illinois', $event->location);
        $this->assertSame('2026-03-08 06:00:00', $event->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-03-09 05:00:00', $event->ends_at->utc()->toDateTimeString());

        foreach ([
            '2026-03-08 05:59:59.999999' => '0',
            '2026-03-08 06:00:00.000000' => '1',
            '2026-03-09 04:59:59.999999' => '1',
            '2026-03-09 05:00:00.000000' => '0',
        ] as $instant => $shown) {
            $this->travelTo(CarbonImmutable::parse($instant, 'UTC'));
            $form = $this->get('/')->assertOk()->assertViewHas('giveawayShown', $shown);
            if ($shown === '1') {
                $form->assertSee('We are currently at <strong>Spring Gathering in Chicago, Illinois</strong> and are holding a giveaway', false)
                    ->assertSee('Enter me in the giveaway at Spring Gathering')
                    ->assertSee("I'm not interested in the giveaway", false)
                    ->assertDontSee('<select id="selected_event_id"', false);
            }
        }

        $this->patch(route('admin.events.update', $event), [...$input, 'name' => 'Spring Gathering Revised', 'location' => 'Evanston, Illinois'])->assertStatus(303);
        $this->get(route('admin.events.edit', $event))->assertOk()->assertSee('spring-gathering')->assertSee('Evanston, Illinois');
        $this->assertSame('spring-gathering', $event->refresh()->slug);
        $this->assertSame('Evanston, Illinois', $event->location);

        $officer->forceFill(['is_convention_manager' => false])->save();
        $this->get(route('admin.events.edit', $event))->assertForbidden();
        $this->patch(route('admin.events.update', $event), $input)->assertForbidden();
    }

    public function test_local_midnight_offset_changes_do_not_shift_the_next_day_boundary(): void
    {
        $window = EventWindow::fromDates('2018-11-04', '2018-11-04', 'America/Sao_Paulo');

        $this->assertSame('2018-11-04 03:00:00', $window->start->toDateTimeString());
        $this->assertSame('2018-11-05 02:00:00', $window->end->toDateTimeString());
    }

    public function test_repeated_local_midnight_uses_its_first_occurrence_for_both_boundaries(): void
    {
        $before = EventWindow::fromDates('2021-10-28', '2021-10-28', 'Asia/Amman');
        $after = EventWindow::fromDates('2021-10-29', '2021-10-29', 'Asia/Amman');

        $this->assertSame('2021-10-28 21:00:00', $before->end->toDateTimeString());
        $this->assertSame('2021-10-28 21:00:00', $after->start->toDateTimeString());
    }

    public function test_past_referrals_remain_editable_and_giveaway_is_a_separate_explicit_choice(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 16:00:00', 'UTC'));
        $past = $this->saveEvent('Past Convention', '2026-11-20', '2026-11-21', false);
        $first = $this->saveEvent('Open Convention', '2026-11-28', '2026-11-28', true);
        $second = $this->saveEvent('Second Convention', '2026-11-28', '2026-11-29', true);

        $form = $this->get('/?convention=past-convention&source=information-flier')->assertOk()
            ->assertViewHas('referral', (string) $past->id)
            ->assertViewHas('giveawayChoice', '')
            ->assertViewHas('selectedSource', 'information-flier')
            ->assertSee('We are currently at <strong>multiple conventions</strong> where we are holding giveaways', false)
            ->assertSee('Prizes must be claimed at the convention.')
            ->assertSee('Enter me in the giveaway at Open Convention')
            ->assertSee('Enter me in the giveaway at Second Convention')
            ->assertDontSee('Enter me in the giveaway at Past Convention')
            ->assertSee("I'm not interested in the giveaways", false)
            ->assertDontSee('<select id="selected_event_id"', false);
        $attempt = $this->registrationAttemptFrom($form);
        $this->post('/registrations', [...$attempt, ...$this->answers()])->assertSessionHasErrors('giveaway_answer');
        $this->post('/registrations', [
            ...$attempt, ...$this->answers(), 'first_name' => '', 'giveaway_choice' => (string) $second->id,
        ])->assertSessionHasErrors('first_name');
        $this->get('/')->assertOk()->assertViewHas('giveawayChoice', (string) $second->id)
            ->assertSee('name="giveaway_choice" value="'.$second->id.'" checked required', false);
        $this->post('/registrations', [
            ...$attempt, ...$this->answers(),
            'referral' => (string) $first->id, 'giveaway_choice' => (string) $second->id, 'source_key' => 'sponsor-token',
        ])->assertStatus(303);

        $saved = Registration::sole();
        $this->assertSame($first->id, $saved->referralEvent->id);
        $this->assertSame($second->id, $saved->selectedEvent->id);
        $this->assertSame('sponsor-token', $saved->source_key);
        $this->assertTrue($saved->giveaway_answer);
        $this->assertFalse($saved->giveawayEntries()->sole()->retroactive);
        $this->post('/registrations', $attempt)->assertStatus(303);
        $this->assertDatabaseCount('registrations', 1);
        $this->assertDatabaseCount('giveaway_entries', 1);
        Http::assertSentCount(1);
    }

    public function test_fresh_hero_and_qr_links_ignore_prior_answers_and_unsigned_flash_cannot_resume(): void
    {
        $ordinary = $this->registrationAttemptFrom($this->get('/?source=pin'));
        $this->post('/registrations', $ordinary + ['first_name' => 'Previous', 'comments' => 'Old notes'])
            ->assertSessionHasErrors('email');
        $fresh = $this->get('/?source=hero')->assertOk()->assertViewHas('heroEntry', true)
            ->assertViewHas('newsletter', true)->assertDontSee('Previous')->assertDontSee('Old notes')
            ->assertDontSee('Please review the following fields');
        $hero = $this->registrationAttemptFrom($fresh) + ['hero_entry' => '1'];
        $this->assertNotSame($ordinary['submission_attempt_id'], $hero['submission_attempt_id']);
        $this->post('/registrations', $hero + ['first_name' => 'Unrelated'])->assertSessionHasErrors('email');
        $qr = $this->get('/?source=pin')->assertViewHas('selectedSource', 'pin')
            ->assertViewHas('heroEntry', false)->assertDontSee('Unrelated');
        $this->assertNotSame($hero['submission_attempt_id'], $qr->viewData('attemptId'));

        $forged = $ordinary + ['hero_entry' => '1', 'email' => 'unrelated@example.test'];
        $clean = $this->withSession(['_old_input' => $forged])->get('/')->assertViewHas('heroEntry', false)
            ->assertDontSee('unrelated@example.test');
        $this->assertNotSame($ordinary['submission_attempt_id'], $clean->viewData('attemptId'));
        Http::assertNothingSent();
    }

    public function test_signed_hero_entry_survives_validation_and_freezes_generic_credit_separately_from_entry(): void
    {
        config(['services.hero.capture_enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:00:00.123456', 'UTC'));
        $event = $this->saveEvent('Sample Con', '2026-12-14', '2026-12-14', true);
        $form = $this->get('/?source=hero')->assertOk()->assertSee('name="hero_entry" value="1"', false);
        $attempt = $this->registrationAttemptFrom($form);
        $this->post('/registrations', $attempt)->assertStatus(419);
        $this->post('/registrations', $attempt + ['hero_entry' => '1'])->assertSessionHasErrors('email');
        $this->assertDatabaseEmpty('registration_responses');
        $retry = $this->get('/')->assertViewHas('heroEntry', true);
        $this->assertSame($attempt, $this->registrationAttemptFrom($retry));
        $answers = $attempt + $this->answers() + [
            'hero_entry' => '1', 'source_key' => 'pin', 'giveaway_choice' => (string) $event->id,
        ];
        $this->post('/registrations', $answers)->assertStatus(303);
        $this->post('/registrations', $answers)->assertStatus(303);
        $this->assertDatabaseCount('registration_responses', 1);
        $this->assertDatabaseCount('giveaway_entries', 1);
        $event->update(['name' => 'Renamed']);
        $response = Registration::sole()->response;
        $this->assertSame([$event->id, 'Sample Con'], [$response->giveaway_event_id, $response->giveaway_event_name]);
        $this->assertTrue(Str::isUuid($response->hero_request_id));
        $this->assertStringNotContainsString('avery@example.test', $response->getRawOriginal('hero_payload'));
        $this->assertSame([
            'email_address' => 'avery@example.test', 'first_name' => 'Avery', 'last_name' => 'Sample',
            'event_id' => 0, 'event_name' => 'Ribbon registration', 'accepted_at' => '2026-12-14T16:00:00.123456Z',
            'dry_run' => false,
        ], $response->hero_payload);
        $invitation = [
            'hero_status' => 'invitation_ready', 'xp_status' => 'recorded',
            'next_step_url' => 'https://tg-hero.test/invitations/'.Str::uuid(),
            'next_step_expires_at' => now()->addDay()->toISOString(),
        ];
        $private = RegistrationConfirmation::render(Registration::sole(), 'subscribed', $invitation, true);
        $this->assertStringContainsString('"Sample Con" Giveaway', $private);
        $this->assertStringContainsString('We recorded your ribbon bonus credit.', $private);
        $this->assertStringContainsString($invitation['next_step_url'], $private);
        $this->assertStringNotContainsString('Newsletter', $private);
        $this->assertDatabaseEmpty('jobs');
        Http::assertSentCount(1);
    }

    public function test_ordinary_credit_uses_final_answers_and_only_active_nonretired_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:00:00', 'UTC'));
        $first = $this->saveEvent('First', '2026-12-14', '2026-12-14', true);
        $second = $this->saveEvent('Second', '2026-12-14', '2026-12-14', false);
        $past = $this->saveEvent('Past', '2026-12-13', '2026-12-13', false);
        $submit = function (Event $referral, string $choice = '0') {
            $form = $this->get('/?convention=first')->assertViewHas('heroEntry', false);
            $attempt = $this->registrationAttemptFrom($form);
            $this->post('/registrations', $attempt + $this->answers() + [
                'referral' => (string) $referral->id, 'giveaway_choice' => $choice,
            ])->assertStatus(303);

            return Registration::latest('id')->firstOrFail()->response;
        };

        $this->assertNull($submit($first));
        config(['services.hero.capture_enabled' => true]);
        $ordinary = $this->registrationAttemptFrom($this->get('/'));
        $this->post('/registrations', $ordinary + ['hero_entry' => '1'])->assertStatus(419);
        $this->assertSame($first->id, $submit($second, (string) $first->id)->hero_event_id);
        $credit = $submit($second);
        $this->assertSame($second->id, $credit->hero_event_id);
        $this->assertNull($credit->giveaway_event_id);
        $this->assertSame(0, $submit($past)->hero_event_id);
        $first->forceFill(['retired_at' => now()])->save();
        $sole = $submit($first);
        $this->assertSame($second->id, $sole->hero_event_id);
        $this->assertNotSame($credit->hero_request_id, $sole->hero_request_id);
        $second->update(['name' => 'Renamed']);
        $this->assertSame('Second', $credit->refresh()->hero_payload['event_name']);
        $private = RegistrationConfirmation::render(Registration::findOrFail($credit->registration_id), hero: [
            'hero_status' => 'registration_complete', 'xp_status' => 'recorded',
            'next_step_url' => null, 'next_step_expires_at' => null,
        ]);
        $this->assertStringContainsString('We recorded your ribbon bonus credit for Second.', $private);
        $this->assertStringNotContainsString('Giveaway', $private);
        $this->assertDatabaseCount('giveaway_entries', 1);
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_local_midnight_and_later_backfill_cannot_change_accepted_credit(): void
    {
        config(['services.hero.capture_enabled' => true]);
        $input = $this->eventInput('Central', '2026-12-14', '2026-12-14', false, 'America/Chicago');
        $event = app(SaveEvent::class)->handle(null, $input);
        foreach (['05:59:59.999999' => 0, '06:00:00.000000' => $event->id] as $time => $expected) {
            $this->travelTo(CarbonImmutable::parse('2026-12-14 '.$time, 'UTC'));
            $this->post('/registrations', $this->registrationAttemptFrom($this->get('/')) + $this->answers())
                ->assertStatus(303);
            $this->assertSame($expected, Registration::latest('id')->firstOrFail()->response->hero_event_id);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-14 07:00:00', 'UTC'));
        app(SaveEvent::class)->handle($event, [...$input, 'start_date' => '2026-12-13', 'giveaway_enabled' => true]);
        $this->assertDatabaseCount('giveaway_entries', 2);
        $first = Registration::oldest('id')->firstOrFail()->response;
        $this->assertSame(0, $first->hero_event_id);
        $this->assertNull($first->giveaway_event_id);
    }

    public function test_legacy_forms_omit_the_giveaway_and_cannot_add_an_unsigned_answer(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 16:00:00', 'UTC'));
        $event = $this->saveEvent('Open Convention', '2026-11-28', '2026-11-28', true);
        $attemptId = (string) Str::uuid();
        $attempt = [
            'submission_attempt_id' => $attemptId,
            'submission_attempt_signature' => hash_hmac('sha256', session()->token().':'.$attemptId, config('app.key')),
        ];

        $this->post('/registrations', [
            ...$attempt, ...$this->answers(),
            'giveaway_shown' => '1', 'giveaway_answer' => '1', 'selected_event_id' => (string) $event->id,
        ])->assertStatus(419);

        $this->post('/registrations', [
            ...$attempt, ...$this->answers(), 'source_key' => 'talked-with-volunteer',
        ])->assertStatus(303);
        $registration = Registration::sole();
        $this->assertNull($registration->giveaway_answer);
        $this->assertSame('volunteer', $registration->source_key);
        $this->assertDatabaseEmpty('giveaway_entries');
    }

    public function test_stale_form_preserves_answers_and_requires_explicit_decline_when_the_event_closes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 16:00:00', 'UTC'));
        $event = $this->saveEvent('Closing Convention', '2026-11-28', '2026-11-28', true);
        $fresh = $this->get('/')->assertViewHas('giveawayChoice', '');
        $input = [...$this->registrationAttemptFrom($fresh), ...$this->answers(), 'comments' => 'Retain my sample note'];
        app(SaveEvent::class)->handle($event, $this->eventInput($event->name, '2026-11-28', '2026-11-28', false));

        $this->post('/registrations', [
            ...$input, 'giveaway_choice' => (string) $event->id,
        ])->assertSessionHasErrors('selected_event_id');
        $this->assertDatabaseEmpty('registrations');

        $retry = $this->get('/')->assertOk()->assertSee('Retain my sample note')
            ->assertSee("I'm not interested in the giveaway", false)->assertDontSee('Enter me in the giveaway at');
        $this->assertSame($this->registrationAttemptFrom($fresh), $this->registrationAttemptFrom($retry));
        $this->post('/registrations', [...$input, 'giveaway_choice' => '0'])->assertStatus(303);
        $this->assertFalse(Registration::sole()->giveaway_answer);
        $this->assertDatabaseEmpty('giveaway_entries');

        $newAttempt = $this->get('/')->assertViewHas('giveawayShown', '0');
        $this->post('/registrations', [...$this->registrationAttemptFrom($newAttempt), ...$this->answers()])->assertStatus(303);
        $this->assertNull(Registration::latest('id')->firstOrFail()->giveaway_answer);
    }

    public function test_backfill_uses_selected_event_or_the_sole_revised_event_including_disabled_overlaps(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
        $target = $this->saveEvent('Target Convention', '2026-11-28', '2026-11-29', false);
        $other = $this->saveEvent('Disabled Overlap', '2026-11-28', '2026-11-30', false);
        $single = $this->registration('2026-11-27 12:00:00');
        $overlap = $this->registration('2026-11-28 12:00:00');
        $selected = $this->registration('2026-11-28 12:00:00', $target->id);
        $wrongEvent = $this->registration('2026-11-27 12:00:00', $other->id);
        $declined = $this->registration('2026-11-27 12:00:00', answer: false);
        $future = $this->registration('2026-11-28 19:00:00');

        $enabled = $this->eventInput($target->name, '2026-11-27', '2026-11-29', true);
        app(SaveEvent::class)->handle($target, $enabled);
        $this->assertSame([$single->id, $selected->id], $target->giveawayEntries()->orderBy('registration_id')->pluck('registration_id')->all());
        $this->assertSame([true, true], $target->giveawayEntries()->orderBy('registration_id')->get()->pluck('retroactive')->all());
        $this->assertNull($single->refresh()->selected_event_id);

        app(SaveEvent::class)->handle($target, [...$enabled, 'giveaway_enabled' => false]);
        app(SaveEvent::class)->handle($target, [...$enabled, 'stop_date' => '2026-11-27']);
        $this->assertDatabaseCount('giveaway_entries', 2);
        $this->assertFalse($target->refresh()->acceptsEntriesAt(now('UTC')));
        $this->assertSame([$overlap->id, $wrongEvent->id, $declined->id, $future->id],
            Registration::whereDoesntHave('giveawayEntries')->orderBy('id')->pluck('id')->all());
    }

    private function saveEvent(string $name, string $start, string $stop, bool $enabled): Event
    {
        return app(SaveEvent::class)->handle(null, $this->eventInput($name, $start, $stop, $enabled));
    }

    private function eventInput(string $name, string $start, string $stop, bool $enabled, string $timezone = 'UTC'): array
    {
        return ['name' => $name, 'start_date' => $start, 'stop_date' => $stop, 'timezone' => $timezone, 'giveaway_enabled' => $enabled];
    }

    private function registration(string $accepted, ?int $selected = null, ?bool $answer = null): Registration
    {
        return Registration::create([
            'submission_attempt_id' => (string) Str::uuid(), 'first_name' => 'Avery', 'last_name' => 'Sample',
            'email' => 'avery@example.test', 'email_key' => 'avery@example.test', 'newsletter' => false,
            'selected_event_id' => $selected, 'giveaway_answer' => $answer, 'accepted_at' => CarbonImmutable::parse($accepted, 'UTC'),
        ]);
    }

    private function registrationAttemptFrom(TestResponse $form): array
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
            'first_name' => 'Avery', 'last_name' => 'Sample', 'email' => 'avery@example.test',
            'email_confirmation' => 'avery@example.test', 'cf-turnstile-response' => 'test-token',
        ];
    }
}
