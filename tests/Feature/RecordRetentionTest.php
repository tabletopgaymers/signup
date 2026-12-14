<?php

namespace Tests\Feature;

use App\Actions\RunGiveawayDraw;
use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Models\RegistrationResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecordRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'services.microsoft.tenant' => self::TENANT,
            'services.mailchimp.enabled' => false,
            'winner-mail.transport' => 'disabled',
        ]);
    }

    public function test_download_and_prune_use_the_same_review_and_deny_ungranted_ids(): void
    {
        $this->actingAs($actor = $this->officer());
        $selected = $this->registration();
        $unselected = $this->registration();
        $this->get('/admin/registrations.csv')->assertOk();
        $this->get('/admin/retention')->assertForbidden();
        $this->post('/admin/retention/confirm')->assertForbidden();
        config(['retention.prune.'.$actor->id => ['registrations' => [$selected->id, $selected->id]]]);
        $this->get('/admin/retention')->assertOk();
        $this->post('/admin/retention/preview', ['registration_ids' => (string) $unselected->id])->assertForbidden();

        $path = '/admin/retention';
        $payload = $this->reviewed($path, (string) $selected->id);
        $this->post($path.'/confirm', $payload)->assertSessionHasErrors('selection');
        $this->download($path, $payload)->assertSee('fixture'.$selected->id.'@example.test')->assertDontSee($unselected->email);
        $this->get($path)->assertOk();
        $this->assertModelExists($selected);
        $selected->update(['comments' => 'Changed after review']);
        $this->post($path.'/confirm', $payload)->assertSessionHasErrors('selection');
        $this->assertModelExists($selected);
        $payload = $this->reviewed($path, (string) $selected->id);
        $this->download($path, $payload);
        $this->post($path.'/confirm', $payload)->assertStatus(303);
        $this->assertModelMissing($selected);
        $this->assertModelExists($unselected);
        $this->assertDatabaseHas('retention_audits', ['actor_id' => $actor->id, 'operation' => 'prune']);
    }

    public function test_pruning_binds_response_settlement_without_exporting_private_inputs(): void
    {
        $this->actingAs($actor = $this->officer());
        $record = $this->registration();
        config([
            'retention.prune.'.$actor->id => ['registrations' => [$record->id, $record->id]],
            'services.hero.capture_enabled' => true,
        ]);
        foreach (['stage', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            RegistrationResponse::capture($record, null, false);
            $this->assertDatabaseEmpty('registration_responses');
        }
        $this->app->instance('env', 'testing');
        RegistrationResponse::capture($record, null, false);
        $response = $record->response;
        $response->settled_at = null;
        $response->save();
        $path = '/admin/retention';
        $blocked = $this->reviewed($path, (string) $record->id);
        $this->download($path, $blocked)->assertSee('Responses')
            ->assertDontSee($response->hero_request_id)->assertDontSee('hero_payload');
        $this->post($path.'/confirm', $blocked)->assertSessionHasErrors('selection');
        $this->assertModelExists($response);
        $response->settled_at = now();
        $response->save();
        $this->post($path.'/download', $blocked)->assertSessionHasErrors('selection');
        $allowed = $this->reviewed($path, (string) $record->id);
        $this->download($path, $allowed);
        $this->post($path.'/confirm', $allowed)->assertStatus(303);
        $this->assertModelMissing($response);
        $this->assertModelMissing($record);
    }

    public function test_frozen_pool_and_claimed_newsletter_are_preserved(): void
    {
        $this->actingAs($actor = $this->officer());
        $event = $this->event();
        $first = $this->registration(event: $event);
        $second = $this->registration(event: $event);
        $final = app(RunGiveawayDraw::class)->handle($event, $actor, (string) Str::uuid(), 'final', 1);
        $winner = $final->winners()->sole()->registration_id === $first->id ? $first : $second;
        $loser = $winner->is($first) ? $second : $first;
        $plain = $this->registration();
        $sync = NewsletterSync::record($plain);
        $sync->forceFill(['claim_token' => (string) Str::uuid(), 'claim_until' => now()->addMinute()])->save();
        config(['retention.prune.'.$actor->id => ['registrations' => [$first->id, $plain->id]]]);
        $path = '/admin/retention';
        foreach ([$winner, $loser, $plain] as $record) {
            $payload = $this->reviewed($path, (string) $record->id);
            $this->download($path, $payload);
            $this->post($path.'/confirm', $payload)->assertSessionHasErrors('selection');
            $this->assertModelExists($record);
        }
        $this->assertSame($final->id, $event->refresh()->final_draw_id);
        $this->assertDatabaseEmpty('retention_audits');
    }

    public function test_retirement_survives_active_work_and_preserves_the_referral_after_removal(): void
    {
        $this->actingAs($actor = $this->officer());
        $event = $this->event();
        $registration = $this->registration(event: $event);
        $other = $this->event();
        config([
            'retention.prune.'.$actor->id => ['registrations' => [$registration->id, $registration->id]],
            'winner-mail.transport' => 'graph',
        ]);
        $draw = app(RunGiveawayDraw::class)->handle($event, $actor, (string) Str::uuid(), 'final', 1,
            ['subject' => 'Rehearsal', 'html' => '<p>Fixture</p>']);
        $draw->update(['results_released_at' => now()]);
        $winner = $draw->winners()->sole();
        $notice = $draw->notifications()->sole();
        $path = "/admin/events/{$event->id}/retirement";
        $this->post($path.'/confirm')->assertForbidden();
        config(['retention.retire.'.$actor->id => [
            'events' => [$event->id, $event->id], 'registrations' => [$registration->id, $registration->id],
        ]]);
        $this->get("/admin/events/{$other->id}/retirement")->assertForbidden();
        $payload = $this->reviewed($path, (string) $registration->id);
        $this->download($path, $payload);
        $this->post($path.'/confirm', $payload)->assertSessionHasErrors('selection');
        $this->assertNotNull($event->refresh()->retired_at);
        $this->assertSame($draw->id, $event->final_draw_id);
        $this->assertModelExists($notice);
        $this->assertFalse($event->acceptsEntriesAt(now('UTC')));
        $this->assertSame([], $event->availableDrawKinds());
        $this->post(route('admin.draws.follow-up.store', [$event, $draw, $winner]))->assertNotFound();

        $late = $this->registration();
        app(SaveEvent::class)->handle($event, $event->only(['name', 'timezone', 'start_date', 'stop_date']) + ['giveaway_enabled' => false]);
        app(SaveEvent::class)->handle($event, $event->only(['name', 'timezone', 'start_date', 'stop_date']) + ['giveaway_enabled' => true]);
        $this->assertFalse($late->giveawayEntries()->exists());
        try {
            app(RunGiveawayDraw::class)->handle($event, $actor, (string) Str::uuid(), 'supplemental', 1);
            $this->fail('A retired giveaway accepted a new draw.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('kind', $error->errors());
        }

        $settle = "$path/notifications/{$notice->id}/settle";
        $attempt = $notice->sendAttempts()->create([
            'attempt_number' => 1, 'claimed_at' => now()->subMinute(), 'expires_at' => now()->addMinute(),
        ]);
        $notice->update(['send_state' => 'sending', 'claim_expires_at' => now()->addMinute()]);
        $this->get($settle)->assertForbidden();
        config(['retention.settle_uncertain.'.$actor->id => ['notifications' => [$notice->id + 1, $notice->id + 1]]]);
        $this->get($settle)->assertForbidden();
        config(['retention.settle_uncertain.'.$actor->id => ['notifications' => [$notice->id, $notice->id]]]);
        $this->get($settle)->assertStatus(409);
        $notice->update(['send_state' => 'uncertain', 'claim_expires_at' => null]);
        $attempt->update(['outcome' => 'uncertain', 'finished_at' => now()]);
        $settlement = ['review' => $this->get($settle)->assertOk()->viewData('digest'), 'confirm' => '1'];
        $attempt->update(['provider_status' => 502]);
        $this->post($settle, $settlement)->assertSessionHasErrors('review');
        $this->assertNull($notice->refresh()->retirement_settled_at);
        $settlement['review'] = $this->get($settle)->assertOk()->viewData('digest');
        $this->post($settle, $settlement)->assertStatus(303);
        $this->assertSame('uncertain', $notice->refresh()->send_state);
        $this->assertSame('uncertain', $attempt->refresh()->outcome);
        $this->assertNotNull($notice->retirement_settled_at);
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseHas('retention_audits', [
            'actor_id' => $actor->id, 'operation' => 'settle_uncertain', 'notification_id' => $notice->id,
        ]);
        $this->post($path.'/confirm', $payload)->assertSessionHasErrors('selection');
        $payload = $this->reviewed($path, (string) $registration->id);
        $this->download($path, $payload);
        $this->post($path.'/confirm', $payload)->assertStatus(303);
        $this->assertNull($event->refresh()->final_draw_id);
        $this->assertNotNull($event->retired_at);
        $this->assertSame([], $event->availableDrawKinds());
        $this->assertModelMissing($registration);
        $this->assertModelMissing($draw);
        $this->assertModelExists($other);
        $this->assertModelExists($late);
        $this->get('/?convention='.$event->slug)->assertOk()->assertSee($event->name);
        $this->assertDatabaseHas('retention_audits', ['actor_id' => $actor->id, 'operation' => 'retire_removed']);
    }

    public function test_newsletter_reassignment_requires_exact_consent_provenance_and_discloses_the_change(): void
    {
        $this->actingAs($actor = $this->officer());
        $old = $this->registration();
        $new = $this->registration();
        $new->update(['email' => $old->email, 'email_key' => $old->email_key, 'accepted_at' => now()->addMinute()]);
        config(['services.mailchimp.server_prefix' => 'us1', 'services.mailchimp.audience_id' => 'fixture']);
        $sync = NewsletterSync::record($old);
        $this->assertSame($sync->target_key, $old->refresh()->newsletter_target_key);
        $sync->handled_registration_id = $old->id;
        $sync->save();
        config(['retention.prune.'.$actor->id => ['registrations' => [$old->id, $old->id]]]);
        $path = '/admin/retention';
        $blocked = $this->reviewed($path, (string) $old->id);
        $this->download($path, $blocked)->assertSee('Hold for settlement');
        $this->post($path.'/confirm', $blocked)->assertSessionHasErrors('selection');

        $new->forceFill(['newsletter_target_key' => str_repeat('x', 64)])->save();
        $foreign = $this->reviewed($path, (string) $old->id);
        $this->download($path, $foreign)->assertSee('Hold for settlement');
        $this->post($path.'/confirm', $foreign)->assertSessionHasErrors('selection');

        $new->forceFill(['newsletter_target_key' => $sync->target_key])->save();
        $response = $this->post($path.'/preview', ['registration_ids' => (string) $old->id])->assertOk()
            ->assertSee('Reassign latest and clear handled reference');
        $change = $response->viewData('review')['newsletterPlan'][0];
        $this->assertSame($old->id, $change['old_latest_id']);
        $this->assertSame($new->id, $change['new_latest_id']);
        $this->assertNull($change['new_handled_id']);
        $allowed = ['registration_ids' => (string) $old->id, 'review' => $response->viewData('review')['digest'], 'confirm' => '1'];
        $csv = $this->download($path, $allowed)->getContent();
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $csv);
        rewind($stream);
        while (($row = fgetcsv($stream, escape: '')) !== false && $row[0] !== 'Newsletter change') {
        }
        fclose($stream);
        $this->assertSame($change, json_decode($row[2], true));
        $this->post($path.'/confirm', $allowed)->assertStatus(303);
        $this->assertModelMissing($old);
        $this->assertSame($new->id, $sync->refresh()->latest_registration_id);
        $this->assertNull($sync->handled_registration_id);
        Http::assertNothingSent();
    }

    private function officer(): User
    {
        return User::factory()->create(['microsoft_tenant_id' => self::TENANT, 'microsoft_object_id' => (string) Str::uuid()]);
    }

    private function event(): Event
    {
        return app(SaveEvent::class)->handle(null, [
            'name' => 'Fixture '.Str::random(6), 'timezone' => 'UTC', 'start_date' => now('UTC')->toDateString(),
            'stop_date' => now('UTC')->toDateString(), 'giveaway_enabled' => true,
        ]);
    }

    private function registration(?Event $event = null): Registration
    {
        $next = Registration::count() + 1;
        $email = 'fixture'.$next.'@example.test';
        $entry = Registration::create([
            'first_name' => 'Synthetic', 'last_name' => 'Winner', 'email' => $email, 'email_key' => $email,
            'newsletter' => true, 'accepted_at' => now('UTC'), 'submission_attempt_id' => (string) Str::uuid(),
        ]);
        $event?->giveawayEntries()->create(['registration_id' => $entry->id, 'entered_at' => now('UTC'), 'retroactive' => false]);

        return $entry;
    }

    private function reviewed(string $path, string $ids): array
    {
        $response = $this->post($path.'/preview', ['registration_ids' => $ids])->assertOk()->assertSee('Download reviewed CSV');

        return ['registration_ids' => $ids, 'review' => $response->viewData('review')['digest'], 'confirm' => '1'];
    }

    private function download(string $path, array $payload): TestResponse
    {
        return $this->post($path.'/download', $payload)->assertOk()->assertDownload('retention-selection.csv');
    }
}
