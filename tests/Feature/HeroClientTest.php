<?php

namespace Tests\Feature;

use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\HeroError;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class HeroClientTest extends TestCase
{
    private const URL = 'https://tg-hero.test/api/v1/ribbon-registrations';

    private const PAYLOAD = [
        'email_address' => 'river@example.test', 'first_name' => 'River', 'last_name' => 'Sample',
        'event_id' => 42, 'event_name' => 'Sample Con', 'accepted_at' => '2026-12-14T17:59:59.999999Z',
    ];

    private const LIVE = [
        'hero_status' => 'invitation_ready', 'xp_status' => 'recorded',
        'next_step_url' => 'https://tg-hero.test/invitations/10000000-0000-4000-8000-000000000002',
        'next_step_expires_at' => '2026-12-29T18:01:00.000000Z',
    ];

    private HeroClient $client;

    private RegistrationResponse $work;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://tg-signup.test',
            'services.hero.enabled' => true, 'services.hero.api_key' => 'synthetic',
            'services.hero.base_url' => RegistrationResponse::LOCAL_HERO, 'services.registration_mail.transport' => 'smtp',
        ]);
        $this->client = new HeroClient;
        $this->work = (new RegistrationResponse)->forceFill([
            'origin' => 'testing', 'transport' => 'smtp', 'hero_target' => RegistrationResponse::LOCAL_HERO,
            'hero_event_id' => 42, 'hero_request_id' => (string) Str::uuid(), 'hero_payload' => self::PAYLOAD + ['dry_run' => false],
        ]);
    }

    public function test_live_replay_and_status_reuse_identity_while_preview_is_separate(): void
    {
        $planned = [
            'dry_run' => true, 'planned_hero_status' => 'invitation_ready', 'planned_xp_status' => 'recorded',
            'next_step_url' => null, 'next_step_expires_at' => null,
        ];
        $ids = [];
        Http::fake([self::URL.'*' => function (Request $request, array $options) use (&$ids, $planned) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer synthetic'));
            $this->assertSame('POST', $request->method());
            $id = $request->header('TG-Request-Id')[0];
            $this->assertTrue(Str::isUuid($id));
            $ids[] = $id;
            if ($request->url() === self::URL.'/link-status') {
                $this->assertSame('{}', $request->body());
                $reply = ['usable' => false];
            } else {
                $this->assertSame(self::URL, $request->url());
                $this->assertSame(self::PAYLOAD + ['dry_run' => $request['dry_run']], $request->data());
                $reply = $request['dry_run'] ? $planned : self::LIVE;
            }

            return Http::response($reply, 200, ['TG-Request-Id' => $id, 'Cache-Control' => 'private, no-store']);
        }]);
        $this->assertSame($planned, $this->client->dryRun(self::PAYLOAD)->data());
        $this->client->dryRun(self::PAYLOAD);
        $this->assertSame(self::LIVE, $this->client->register($this->work)->data());
        $this->assertSame(self::LIVE, $this->client->register($this->work)->data());
        $this->assertSame(['usable' => false], $this->client->linkStatus($this->work)->data());
        $this->assertCount(3, array_unique($ids));
        $this->assertSame(array_fill(0, 3, $this->work->hero_request_id), array_slice($ids, 2));
    }

    public function test_wrong_signup_origin_blocks_all_hero_paths_and_testing_requires_a_fake(): void
    {
        config(['app.url' => 'https://signup.tabletopgaymers.org']);
        $this->assertSame(HeroError::Blocked, $this->client->register($this->work)->error);
        $this->assertSame(HeroError::Blocked, $this->client->linkStatus($this->work)->error);
        $this->assertSame(HeroError::Blocked, $this->client->dryRun(self::PAYLOAD)->error);
        config(['app.url' => 'https://tg-signup.test']);
        $this->assertSame(HeroError::Blocked, $this->client->register($this->work)->error);
    }

    public function test_mismatched_targets_and_bad_inputs_never_reach_http(): void
    {
        $this->assertSame(HeroError::InvalidRequest, $this->client->dryRun(['event_id' => '42'] + self::PAYLOAD)->error);
        foreach (['', '   '] as $blank) {
            $this->assertSame(HeroError::InvalidRequest, $this->client->dryRun(['accepted_at' => $blank] + self::PAYLOAD)->error);
        }
        $this->work->hero_payload = ['email_address' => 'outside@example.org'] + self::PAYLOAD;
        $this->assertSame(HeroError::InvalidRequest, $this->client->register($this->work)->error);
        $this->assertSame(HeroError::Blocked, $this->client->linkStatus($this->work)->error);
        $this->work->hero_payload = self::PAYLOAD + ['dry_run' => true];
        $this->assertSame(HeroError::InvalidRequest, $this->client->register($this->work)->error);
        $this->work->setRawAttributes(['hero_payload' => 'foreign ciphertext'] + $this->work->getAttributes());
        foreach (['enabled' => false, 'base_url' => 'https://other.test', 'api_key' => ''] as $key => $value) {
            $original = config('services.hero.'.$key);
            config(['services.hero.'.$key => $value]);
            $this->assertSame(HeroError::Blocked, $this->client->register($this->work)->error);
            config(['services.hero.'.$key => $original]);
        }
        foreach (['origin' => 'production', 'hero_target' => 'https://other.test', 'transport' => 'capture-only'] as $key => $value) {
            $copy = clone $this->work;
            $copy->$key = $value;
            $this->assertSame(HeroError::Blocked, $this->client->linkStatus($copy)->error);
        }
        $this->app->instance('env', 'stage');
        $this->assertSame(HeroError::Blocked, $this->client->dryRun(self::PAYLOAD)->error);
        Http::assertNothingSent();
    }

    public function test_bad_replies_are_held_and_temporary_errors_report_the_delay(): void
    {
        $headers = ['TG-Request-Id' => $this->work->hero_request_id, 'Cache-Control' => 'no-store'];
        $sequence = Http::sequence();
        foreach ([
            ['next_step_url' => self::LIVE['next_step_url'].'?unsafe'],
            ['hero_status' => 'registration_required'], ['xp_status' => 'unknown'],
            ['next_step_expires_at' => ''], ['next_step_expires_at' => '   '],
            ['next_step_expires_at' => '2026-12-29T18:01:00Z'], ['dry_run' => true],
        ] as $bad) {
            $sequence->push($bad + self::LIVE, 200, $headers);
        }
        $sequence->push(self::LIVE, 200, ['TG-Request-Id' => (string) Str::uuid()] + $headers)
            ->push(self::LIVE, 200, ['Cache-Control' => 'public'] + $headers)
            ->push(['usable' => 'true'], 200, $headers)
            ->push(['usable' => true, 'url' => 'unexpected'], 200, $headers)
            ->push('{"usable":false,"usable":true}', 200, ['Content-Type' => 'application/json'] + $headers)
            ->pushStatus(302);
        $errors = [[401, HeroError::InvalidKey], [409, HeroError::Conflict], [409, HeroError::Reconcile],
            [429, HeroError::RateLimited], [503, HeroError::Unavailable]];
        foreach ($errors as [$status, $error]) {
            $sequence->push(json_encode(['status' => $status, 'code' => $error->value]), $status,
                ['Content-Type' => 'application/problem+json', 'Retry-After' => '901'] + $headers);
        }
        $sequence->pushResponse(Http::failedConnection());
        Http::fake([self::URL.'*' => $sequence]);
        for ($i = 0; $i < 9; $i++) {
            $this->assertSame(HeroError::Malformed, $this->client->register($this->work)->error);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(HeroError::Malformed, $this->client->linkStatus($this->work)->error);
        }
        $this->assertSame(HeroError::Malformed, $this->client->register($this->work)->error);
        foreach ($errors as [$status, $error]) {
            $result = $this->client->register($this->work);
            $this->assertSame($error, $result->error);
            $this->assertSame($error->retryable() ? 901 : null, $result->retryAfter);
        }
        $this->assertSame(HeroError::Connection, $this->client->register($this->work)->error);
    }
}
