<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VerifyMailchimpTest extends TestCase
{
    private const PING = 'https://us1.api.mailchimp.com/3.0/ping';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mailchimp' => ['api_key' => 'synthetic-key', 'server_prefix' => 'us1']]);
        Http::preventStrayRequests();
    }

    public function test_the_command_sends_one_authenticated_ping(): void
    {
        Http::fake([self::PING => Http::response('synthetic response body')]);

        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential check passed (HTTP 200).')
            ->doesntExpectOutputToContain('synthetic')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::PING
            && $request->hasHeader('Authorization', 'Bearer synthetic-key'));
        Http::assertSentCount(1);
    }

    public function test_invalid_configuration_sends_no_request(): void
    {
        Http::fake();

        config(['services.mailchimp.server_prefix' => 'us1.invalid.example']);
        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential check failed. Missing or invalid configuration.')
            ->assertFailed();

        config(['services.mailchimp.server_prefix' => 'us1', 'services.mailchimp.api_key' => null]);
        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential check failed. Missing or invalid configuration.')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_stage_rejects_the_diagnostic_even_with_configured_credentials(): void
    {
        Http::fake();
        $this->app->instance('env', 'stage');
        config(['services.mailchimp.enabled' => true]);
        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential checks are disabled on Stage.')
            ->assertFailed();
        Http::assertNothingSent();
    }

    public function test_failure_output_contains_only_the_status_or_a_generic_transport_message(): void
    {
        Http::fake([self::PING => Http::sequence()
            ->push('synthetic response body', 302, ['Location' => 'https://elsewhere.example/'])
            ->pushFailedConnection('synthetic transport error')]);

        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential check failed (HTTP 302).')
            ->doesntExpectOutputToContain('synthetic')
            ->assertFailed();

        $this->artisan('setup:verify-mailchimp')
            ->expectsOutput('Mailchimp credential check failed. No HTTP response.')
            ->doesntExpectOutputToContain('synthetic')
            ->assertFailed();

        Http::assertSentCount(2);
    }
}
