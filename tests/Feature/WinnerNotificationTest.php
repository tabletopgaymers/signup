<?php

namespace Tests\Feature;

use App\Actions\DispatchWinnerNotifications;
use App\Actions\RunGiveawayDraw;
use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\Registration;
use App\Models\User;
use App\Models\WinnerMessageTemplate;
use App\Models\WinnerNotification;
use App\Services\WinnerMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WinnerNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    private const MESSAGE = ['subject' => 'Winner at [[EVENT-NAME]]', 'html' => '<p>Hi [[FIRST-NAME]] [[last-Name]]</p>'];

    private const TOKEN_URL = 'https://login.microsoftonline.com/*';

    private const SEND_URL = 'https://graph.microsoft.com/v1.0/users/winners%40example.test/sendMail';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('UTC')->setDate(2026, 11, 29)->setTime(16, 0));
        config([
            'services.microsoft.tenant' => self::TENANT,
            'winner-mail.transport' => 'graph',
            'winner-mail.queue' => 'winner-tests',
            'winner-mail.graph' => [
                'mailbox' => 'winners@example.test', 'tenant_id' => self::TENANT,
                'client_id' => (string) Str::uuid(), 'client_secret' => 'fake',
                'test_recipient' => 'approved@example.test',
            ],
        ]);
        Http::preventStrayRequests();
    }

    public function test_stock_preview_replay_and_released_formats_follow_staff_policy(): void
    {
        $event = $this->giveaway(1);
        $manager = $this->officer(true);
        $officer = $this->officer();
        $stockUrl = route('admin.winner-message.edit');
        $previewUrl = route('admin.draws.confirm', $event);
        $this->actingAs($officer)->get($stockUrl)->assertForbidden();
        $this->put(route('admin.winner-message.update'), self::MESSAGE)->assertForbidden();
        $this->actingAs($manager)->get($stockUrl)->assertOk()->assertSee('[[first-name]]');
        $this->put(route('admin.winner-message.update'), ['subject' => '[[bad-code]]', 'html' => '<p>Body</p>'])
            ->assertSessionHasErrors('subject');
        $this->put(route('admin.winner-message.update'), self::MESSAGE)->assertStatus(303);
        $this->assertSame($manager->id, WinnerMessageTemplate::stock()->editor_id);
        $this->actingAs($officer)->post($previewUrl, ['kind' => 'regular', 'count' => 1])
            ->assertOk()->assertSee('Preview message')->assertDontSee('name="confirmation"', false);
        foreach (['<p><strong>broken</p>', '<p>[[missing]]</p>', '<p><a href="https://example.test/[[first-name]]">link</a></p>'] as $bad) {
            $this->post($previewUrl, ['kind' => 'regular', 'count' => 1, 'preview' => 1, 'html' => $bad] + self::MESSAGE)->assertUnprocessable();
        }

        $inputs = $this->confirmed($event, ['subject' => 'Draw copy for [[EVENT-NAME]]',
            'html' => '<p>Hi [[FIRST-NAME]] [[last-Name]]<br><a href="javascript:alert(1)">Pickup</a></p>']);
        $drawUrl = route('admin.draws.store', $event);
        $this->post($drawUrl, ['subject' => 'Tampered'] + $inputs)->assertSessionHasErrors('kind');
        $this->post($drawUrl, $inputs)->assertStatus(303);
        $draw = GiveawayDraw::sole();
        $this->assertStringNotContainsString('javascript:', $draw->message_html);
        $this->assertSame(self::MESSAGE['subject'], WinnerMessageTemplate::stock()->subject);
        $this->post($drawUrl, $inputs)->assertRedirectToRoute('admin.draws.status', [$event, $draw]);
        $this->assertDatabaseCount('winner_notifications', 1);
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();

        $status = route('admin.draws.status', [$event, $draw]);
        $print = route('admin.draws.print', [$event, $draw]);
        $csv = route('admin.draws.export', [$event, $draw]);
        $this->get($status)->assertOk()->assertSee('winner0@example.test')->assertSee('Queued');
        $this->get($print)->assertOk()->assertSee('<thead>', false)->assertSee('print-screen-only')->assertSee('winner0@example.test');
        $this->assertSame("\"Last name\",\"First name\",Email,Notes\r\n'=Fixture,A<&,winner0@example.test,\r\n",
            $this->get($csv)->assertOk()->streamedContent());
        $other = $this->giveaway(0);
        $this->get(route('admin.draws.print', [$other, $draw]))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($csv)->assertForbidden();
    }


    public function test_preview_rejects_sanitizer_expansion_and_accepts_a_signed_body_at_the_limit(): void
    {
        $this->actingAs($this->officer());
        $event = $this->giveaway(1);
        $body = '<p>'.str_repeat('abcde"', 1500).'</p>';
        $this->assertLessThan(WinnerMessage::MAX_HTML_LENGTH, mb_strlen($body));
        $this->post(route('admin.draws.confirm', $event), [
            'kind' => 'regular', 'count' => 1, 'preview' => 1,
            'subject' => 'A valid subject', 'html' => $body,
        ])->assertUnprocessable()
            ->assertSee('Shorten the message body')
            ->assertSee('abcde&quot;', false)
            ->assertDontSee('name="confirmation"', false);

        $start = "<p>Hi [[first-name]]\n";
        $end = '</p>';
        $signed = $this->confirmed($event, [
            'subject' => 'An approved subject',
            'html' => $start.str_repeat('x', WinnerMessage::MAX_HTML_LENGTH - strlen($start.$end)).$end,
        ]);
        $this->assertSame(WinnerMessage::MAX_HTML_LENGTH, mb_strlen($signed['html']));
        $this->post(route('admin.draws.store', $event), ['html' => str_replace("\n", "\r\n", $signed['html'])] + $signed)->assertStatus(303);
        $this->assertSame($signed['html'], $event->giveawayDraws()->sole()->message_html);
    }

    public function test_queue_failure_and_interruption_release_lists_without_duplicate_sends(): void
    {
        $this->actingAs($officer = $this->officer());
        $event = $this->giveaway(2);
        $dispatch = app(DispatchWinnerNotifications::class);
        $payload = $this->confirmed($event, count: 2);
        DB::statement("create trigger fail_second_winner before insert on jobs when (select count(*) from jobs) > 0 begin select raise(abort, 'synthetic queue outage'); end");
        $this->post(route('admin.draws.store', $event), $payload)->assertStatus(303);
        $partial = GiveawayDraw::sole();
        $this->assertEqualsCanonicalizing(['failed', 'queued'], $partial->notifications()->pluck('queue_outcome')->all());
        $this->assertReleased($event, $partial, 'Could not queue on the first pass');
        DB::statement('drop trigger fail_second_winner');

        $outage = $this->giveaway(1);
        $this->assertQueueUnavailable();
        $this->post(route('admin.draws.store', $outage), $this->confirmed($outage))->assertStatus(303);
        $total = $outage->giveawayDraws()->sole();
        $this->assertSame('failed', $total->notifications()->sole()->queue_outcome);
        $this->assertReleased($outage, $total, 'Could not queue on the first pass');
        Schema::rename('paused_jobs', 'jobs');

        $interrupt = $this->giveaway(2);
        $draw = app(RunGiveawayDraw::class)->handle($interrupt, $officer, (string) Str::uuid(), 'regular', 2, self::MESSAGE);
        $this->get(route('admin.draws.status', [$interrupt, $draw]))->assertOk()->assertDontSee('winner0@example.test');
        $this->get(route('admin.draws.print', [$interrupt, $draw]))->assertNotFound();
        $this->get(route('admin.draws.export', [$interrupt, $draw]))->assertNotFound();
        $dispatch->enqueue($draw->notifications()->first()->id, initial: true);
        $this->fakeGraph(Http::response(status: 202));
        $this->workOne();
        $this->workOne();
        $this->assertSame('accepted', $draw->notifications()->where('send_state', 'accepted')->sole()->send_state);

        $this->assertQueueUnavailable();
        $this->travel(11)->seconds();
        $this->artisan('winners:recover')->assertSuccessful();
        $this->assertReleased($interrupt, $draw, 'First queue outcome unconfirmed');
        $this->assertSame('accepted', $draw->notifications()->where('send_state', 'accepted')->sole()->send_state);
        Schema::rename('paused_jobs', 'jobs');

        $this->artisan('winners:recover')->assertSuccessful();
        $this->artisan('winners:recover')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 3);
        $this->workOne();
        $this->workOne();
        $this->workOne();
        Http::assertSentCount(10);
        $this->assertSame(5, WinnerNotification::where('send_state', 'accepted')->count());
        $this->assertReleased($interrupt, $draw, 'First queue outcome unconfirmed');
    }

    public function test_database_jobs_retry_only_confirmed_rejections_and_an_officer_can_follow_up(): void
    {
        $this->actingAs($officer = $this->officer());
        $event = $this->giveaway(1);
        $draw = app(RunGiveawayDraw::class)->handle($event, $officer, (string) Str::uuid(), 'regular', 1, self::MESSAGE);
        $dispatch = app(DispatchWinnerNotifications::class);
        $dispatch->initial($draw);
        $notification = $draw->notifications()->sole();
        $sends = Http::sequence()->push([], 429, ['Retry-After' => '45'])->push([], 429)->push([], 502)->push([], 202);
        $this->fakeGraph($sends);
        $this->workOne();
        $this->assertSame(now()->timestamp + 45, (int) DB::table('jobs')->value('available_at'));
        $this->travel(44)->seconds();
        $this->assertNull(Queue::connection('database')->pop('winner-tests'));
        $this->travel(1)->seconds();
        $this->workOne();
        $this->assertSame(now()->timestamp + 120, (int) DB::table('jobs')->value('available_at'));
        $this->travel(120)->seconds();
        $this->workOne();
        $this->assertSame('uncertain', $notification->refresh()->send_state);
        $this->assertSame(['temporary', 'temporary', 'uncertain'], $notification->sendAttempts()->orderBy('attempt_number')->pluck('outcome')->all());
        $this->assertDatabaseEmpty('jobs');
        $this->assertReleased($event, $draw, 'Acceptance uncertain');
        Http::assertSent(fn ($request) => $request->url() === self::SEND_URL
            && $request['message']['subject'] === 'Winner at Synthetic giveaway'
            && $request['message']['body']['content'] === '<p>Hi A&lt;&amp; =Fixture</p>'
            && $request['message']['toRecipients'][0]['emailAddress']['address'] === 'approved@example.test'
            && $request['message']['replyTo'][0]['emailAddress']['address'] === 'winners@example.test');

        $winner = $draw->winners()->sole();
        $followUp = route('admin.draws.follow-up.store', [$event, $draw, $winner]);
        $input = ['request_key' => (string) Str::uuid(), 'subject' => 'Pickup update', 'html' => '<p>Hi [[first-name]]</p>'];
        $this->get($followUp)->assertOk()->assertSee('winner0@example.test');
        $this->post($followUp, $input)->assertStatus(303);
        $this->post($followUp, $input)->assertStatus(303);
        $this->assertDatabaseCount('jobs', 1);
        $this->workOne();
        $this->assertReleased($event, $draw, 'Submitted for delivery');
        $this->assertDatabaseCount('giveaway_winners', 1);
        $this->assertDatabaseCount('winner_notifications', 2);
        Http::assertSentCount(8);
    }

    public function test_expired_claims_are_uncertain_and_pre_notification_draws_remain_hidden(): void
    {
        $this->actingAs($officer = $this->officer());
        $event = $this->giveaway(2);
        config(['winner-mail.transport' => 'disabled']);
        $pre = app(RunGiveawayDraw::class)->handle($event, $officer, (string) Str::uuid(), 'regular', 1);
        config(['winner-mail.transport' => 'graph']);
        $draw = app(RunGiveawayDraw::class)->handle($event, $officer, (string) Str::uuid(), 'regular', 1, self::MESSAGE);
        app(DispatchWinnerNotifications::class)->initial($draw);

        $notification = $draw->notifications()->sole();
        $notification->update(['send_state' => 'sending', 'attempts' => 1, 'queued_attempt' => null, 'claim_expires_at' => now()->addMinutes(2)]);
        $notification->sendAttempts()->create(['attempt_number' => 1, 'claimed_at' => now(), 'expires_at' => now()->addMinutes(2)]);
        $this->workOne(); // A second reservation for the same send cannot take over the active claim.
        $this->travel(121)->seconds();
        $this->artisan('winners:recover')->assertSuccessful();
        $this->assertSame('uncertain', $notification->refresh()->send_state);
        $this->assertSame('uncertain', $notification->sendAttempts()->sole()->outcome);
        $this->assertDatabaseEmpty('jobs');
        $this->get(route('admin.draws.status', [$event, $pre]))->assertOk()->assertSee('Results are hidden')
            ->assertDontSee($pre->winners()->sole()->email);
        $this->get(route('admin.draws.print', [$event, $pre]))->assertNotFound();
        $this->get(route('admin.draws.export', [$event, $pre]))->assertNotFound();
        Http::assertNothingSent();
    }

    private function officer(bool $manager = false): User
    {
        return User::factory()->create([
            'microsoft_tenant_id' => self::TENANT, 'microsoft_object_id' => (string) Str::uuid(),
            'is_convention_manager' => $manager,
        ]);
    }

    private function giveaway(int $entrants): Event
    {
        $event = app(SaveEvent::class)->handle(null, [
            'name' => 'Synthetic giveaway', 'start_date' => '2026-11-29', 'stop_date' => '2026-11-29',
            'timezone' => 'UTC', 'giveaway_enabled' => true,
        ]);
        for ($index = 0; $index < $entrants; $index++) {
            $email = "winner$index@example.test";
            $registration = Registration::create([
                'first_name' => 'A<&', 'last_name' => '=Fixture', 'email' => $email, 'email_key' => $email,
                'newsletter' => false, 'accepted_at' => now('UTC'), 'submission_attempt_id' => (string) Str::uuid(),
            ]);
            $event->giveawayEntries()->create(['registration_id' => $registration->id, 'entered_at' => now('UTC'), 'retroactive' => false]);
        }

        return $event;
    }

    private function confirmed(Event $event, array $message = self::MESSAGE, int $count = 1): array
    {
        $input = ['kind' => 'regular', 'count' => $count];
        $preview = $this->post(route('admin.draws.confirm', $event), $input + ['preview' => 1] + $message)
            ->assertOk()->assertSee('Message preview')->assertSee('Sample');

        return $input + ['request_id' => $preview->viewData('requestId'), 'confirmation' => $preview->viewData('confirmation')]
            + $preview->viewData('message');
    }

    private function assertReleased(Event $event, GiveawayDraw $draw, string $message): void
    {
        $this->get(route('admin.draws.status', [$event, $draw]))->assertOk()->assertSee($message);
        $this->get(route('admin.draws.print', [$event, $draw]))->assertOk();
        $this->get(route('admin.draws.export', [$event, $draw]))->assertOk();
    }

    private function workOne(): void
    {
        $job = Queue::connection('database')->pop('winner-tests');
        $this->assertNotNull($job);
        $job->fire();
    }

    private function fakeGraph($sends): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'fake-access-token']),
            self::SEND_URL => $sends,
        ]);
    }

    private function assertQueueUnavailable(): void
    {
        Schema::rename('jobs', 'paused_jobs');
    }
}
