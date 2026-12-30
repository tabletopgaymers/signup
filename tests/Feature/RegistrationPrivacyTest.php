<?php

namespace Tests\Feature;

use App\Jobs\ResolveHeroRegistration;
use App\Jobs\SendRegistrationMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class RegistrationPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_headers_cover_redirects_validation_and_direct_denials(): void
    {
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['services.hero.capture_enabled' => true]);
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
        $form = $this->get('/')->assertOk();

        foreach ([
            $form,
            $this->postJson('/registrations', [
                'submission_attempt_id' => $form->viewData('attemptId'),
                'submission_attempt_signature' => $form->viewData('attemptSignature'),
                'giveaway_shown' => $form->viewData('giveawayShown'),
            ])->assertUnprocessable(),
            $this->postJson('/registrations')->assertStatus(419),
            $this->get('/registrations/thank-you')->assertOk(),
            $this->get('/registrations/thank-you/newsletter')->assertNotFound(),
            $this->get('/auth/microsoft/callback')->assertRedirect(),
            $this->getJson('/admin/hero-recovery')->assertUnauthorized(),
            $this->postJson('/admin/hero-recovery/1')->assertUnauthorized(),
        ] as $response) {
            $response->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        }
        $this->get('/up')->assertHeaderMissing('Referrer-Policy');
    }

    public function test_unexpected_registration_failure_reports_only_safe_context(): void
    {
        config(['app.debug' => false]);
        Log::spy();
        DB::connection()->beforeExecuting(function () {
            throw new RuntimeException('private-sql-binding');
        });
        $this->get('/?source=private-query')->assertStatus(500)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertDontSee('private-sql-binding');
        Log::shouldHaveReceived('error')->once()->with('Signup request failed.', \Mockery::on(
            fn ($context) => $context === ['route' => 'registrations.create', 'type' => RuntimeException::class, 'line' => $context['line']]
        ));
        Log::shouldHaveReceived('error')->once();
    }

    public function test_queue_failures_have_no_private_text_or_chained_exception(): void
    {
        Http::preventStrayRequests();
        config([
            'services.registration_mail' => ['enabled' => true, 'transport' => 'smtp'],
            'services.hero' => ['base_url' => 'https://tg-hero.test', 'work_enabled' => true, 'capture_enabled' => false],
        ]);
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_contains($sql, 'registration_responses')) {
                throw new RuntimeException('private-binding');
            }
        });
        $queue = Queue::connection('database');
        foreach ([new ResolveHeroRegistration(1), new SendRegistrationMessage(1)] as $command) {
            $id = $queue->pushOn('registration-responses', $command);
            $job = $queue->pop('registration-responses');
            try {
                $job->fire();
                $this->fail('Worker must receive a failure.');
            } catch (RuntimeException $error) {
                $this->assertNull($error->getPrevious());
                $this->assertSame('Registration job failed. Job ID: '.$id, $error->getMessage());
                $this->assertStringNotContainsString('private-binding', (string) $error);
            }
        }
    }

    public function test_recovery_command_does_not_report_raw_sql(): void
    {
        DB::connection()->beforeExecuting(function () {
            throw new RuntimeException('private-binding');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Registration response recovery failed.');
        $this->artisan('responses:recover')->run();
    }
}
