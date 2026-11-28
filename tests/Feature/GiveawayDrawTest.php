<?php

namespace Tests\Feature;

use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GiveawayDrawTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.microsoft.tenant' => self::TENANT]);
        $this->travelTo(now('UTC')->setDate(2026, 11, 28)->setTime(16, 0));
    }

    public function test_only_officers_can_confirm_and_run_a_draw_and_a_saved_request_replays(): void
    {
        $event = $this->giveaway();
        $url = route('admin.draws.index', $event);
        $confirm = route('admin.draws.confirm', $event);
        $this->get($url)->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->post($confirm)->assertForbidden();
        $this->get(route('admin.draws.events'))->assertForbidden();
        $this->post($url)->assertForbidden();

        $officer = $this->officer();
        $this->actingAs($officer)->get(route('admin.home'))->assertSee('Giveaway draws');
        $this->get(route('admin.draws.events'))->assertSee($url);
        $this->post($confirm, ['kind' => 'regular', 'count' => 0])->assertSessionHasErrors('count');
        $this->addEntry($event, 'rehearsal@example.test', 'Synthetic Winner');
        $inputs = $this->confirmedDrawFrom($event, 'regular', 1);
        $this->post($url, [...$inputs, 'kind' => 'final'])->assertSessionHasErrors('kind');
        $this->post($url, [...$inputs, 'count' => 2])->assertSessionHasErrors('kind');
        $this->actingAs($this->officer())->post($url, $inputs)->assertSessionHasErrors('kind');
        $this->actingAs($officer);
        $this->assertDatabaseEmpty('giveaway_draws');

        $this->post($url, [...$inputs, 'winner_email' => 'officer-picked@example.test'])->assertStatus(303);
        $draw = GiveawayDraw::sole();
        $this->assertSame($officer->id, $draw->officer_id);
        $this->assertSame('rehearsal@example.test', $draw->winners()->sole()->email);
        $event->update(['giveaway_enabled' => false]);
        $this->post($url, $inputs)->assertStatus(303)->assertSessionHas('draw_result_id', $draw->id);
        $this->get($url)->assertOk()->assertSee('Draw completed. 1 selected from 1 eligible.')
            ->assertDontSee('rehearsal@example.test')->assertDontSee('Synthetic Winner');
        $this->assertDatabaseCount('giveaway_draws', 1);
        $this->assertDatabaseCount('giveaway_winners', 1);
    }

    public function test_draws_deduplicate_snapshots_freeze_the_pool_and_recheck_small_requests(): void
    {
        $this->actingAs($this->officer());
        $event = $this->giveaway();
        $other = $this->giveaway('Other rehearsal');
        $url = route('admin.draws.index', $event);
        $this->addEntry($event, 'DUPLICATE@example.test', 'Earlier', '2026-11-28 00:00:00');
        $this->addEntry($event, 'duplicate@example.test', 'First tie', '2026-11-28 12:00:00');
        $latest = $this->addEntry($event, 'Duplicate@example.test', 'Latest tie', '2026-11-28 12:00:00');
        $this->addEntry($event, 'before@example.test', 'Before', '2026-11-27 23:59:59.999999');
        $this->addEntry($event, 'end@example.test', 'At end', '2026-11-29 00:00:00');
        $this->addEntry($event, 'after-cutoff@example.test', 'After cutoff', '2026-11-28 16:00:00.000001');

        $tooMany = $this->confirmedDrawFrom($event, 'final', 2);
        $this->post($url, $tooMany)->assertStatus(303);
        $this->get($url)->assertSee('Only 1 eligible. No winners selected.')->assertSee('Review and confirm a smaller count');
        $this->assertNull($event->refresh()->final_draw_id);
        $this->assertDatabaseEmpty('giveaway_winners');
        $this->post($url, $this->confirmedDrawFrom($event, 'regular', 1))->assertStatus(303);
        $winner = GiveawayDraw::where('kind', 'regular')->sole()->winners()->sole();
        $this->assertSame($latest->id, $winner->registration_id);
        $this->assertSame('Latest tie', $winner->first_name);
        $this->assertSame('Duplicate@example.test', $winner->email);

        $this->addEntry($event, 'second@example.test', 'Second');
        $this->addEntry($event, 'third@example.test', 'Third');
        $this->post($url, $tooMany)->assertStatus(303);
        $this->assertDatabaseCount('giveaway_draws', 2);
        $this->assertSame(1, GiveawayDraw::where('outcome', 'insufficient')->sole()->available_count);

        $staleRegular = $this->confirmedDrawFrom($event, 'regular', 1);
        $finalInputs = $this->confirmedDrawFrom($event, 'final', 1);
        $this->post($url, $finalInputs)->assertStatus(303);
        $this->post($url, $staleRegular)->assertSessionHasErrors('kind');
        $final = $event->refresh()->finalDraw;
        $this->assertSame(2, $final->available_count);
        $this->assertFalse($event->acceptsEntriesAt(now('UTC')));
        $this->assertTrue($other->acceptsEntriesAt(now('UTC')));
        $this->get('/')->assertViewHas('openGiveaways', fn ($events) => $events->pluck('id')->all() === [$other->id]);

        $supplementalInputs = $this->confirmedDrawFrom($event, 'supplemental', 1);
        $event->update(['giveaway_enabled' => false]);
        $this->post($url, $supplementalInputs)->assertSessionHasErrors('kind');
        $this->assertDatabaseCount('giveaway_draws', 3);
        $this->post($url, $finalInputs)->assertStatus(303);
        $this->post(route('admin.draws.confirm', $event), ['kind' => 'supplemental', 'count' => 1])->assertSessionHasErrors('kind');
        $event = app(SaveEvent::class)->handle($event, [
            'name' => 'Edited rehearsal', 'start_date' => '2026-11-26', 'stop_date' => '2026-11-26',
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
        // Simulate a later associated record with the same clock value to exercise the ID bound.
        $this->addEntry($event, 'late@example.test', 'Late');
        $this->post($url, $this->confirmedDrawFrom($event, 'supplemental', 1))->assertStatus(303);
        $supplemental = GiveawayDraw::where('kind', 'supplemental')->sole();
        $this->assertSame($final->highest_entry_id, $supplemental->highest_entry_id);
        $this->assertEquals($final->cutoff_at, $supplemental->cutoff_at);
        $this->assertEquals($final->window_starts_at, $supplemental->window_starts_at);
        $this->assertEquals($final->window_ends_at, $supplemental->window_ends_at);
        $this->assertSame(1, $supplemental->available_count);
        $this->assertContains($supplemental->winners()->sole()->email_key, ['second@example.test', 'third@example.test']);
        $this->assertDatabaseCount('giveaway_winners', 3);

        $this->addEntry($other, 'duplicate@example.test', 'Other entry');
        $this->post(route('admin.draws.index', $other), $this->confirmedDrawFrom($other, 'regular', 1))->assertStatus(303);
        $this->assertDatabaseCount('giveaway_winners', 4);
    }

    private function officer(): User
    {
        return User::factory()->create([
            'microsoft_tenant_id' => self::TENANT, 'microsoft_object_id' => (string) Str::uuid(),
        ]);
    }

    private function giveaway(string $name = 'Draw rehearsal'): Event
    {
        return app(SaveEvent::class)->handle(null, [
            'name' => $name, 'start_date' => '2026-11-28', 'stop_date' => '2026-11-28',
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
    }

    private function addEntry(Event $event, string $email, string $name, string $acceptedAt = '2026-11-28 16:00:00'): Registration
    {
        $registration = Registration::create([
            'first_name' => $name, 'last_name' => 'Fixture', 'email' => $email, 'email_key' => Str::lower($email),
            'newsletter' => false, 'accepted_at' => $acceptedAt, 'submission_attempt_id' => (string) Str::uuid(),
        ]);
        $event->giveawayEntries()->create(['registration_id' => $registration->id, 'entered_at' => $acceptedAt, 'retroactive' => false]);

        return $registration;
    }

    private function confirmedDrawFrom(Event $event, string $kind, int $count): array
    {
        $response = $this->post(route('admin.draws.confirm', $event), compact('kind', 'count'))->assertOk();

        return compact('kind', 'count') + [
            'request_id' => $response->viewData('requestId'), 'confirmation' => $response->viewData('confirmation'),
        ];
    }
}
