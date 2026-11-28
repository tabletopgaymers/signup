<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Tests\TestCase;

class MicrosoftTestSignInTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    private const FIXED_ADMIN = 'f1e2f703-8124-4ff4-9462-00c114b46aac';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'services.microsoft.tenant' => self::TENANT,
            'services.microsoft.bootstrap_tenant_id' => self::TENANT,
            'services.microsoft.bootstrap_object_id' => self::FIXED_ADMIN,
        ]);
        Socialite::shouldReceive('forgetDrivers')->never();
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_routes_return_404_when_disabled_and_keep_csrf_when_enabled(): void
    {
        // Laravel skips its normal CSRF check in the testing environment.
        $this->app->instance('env', 'local');
        foreach ([false, null, 'false'] as $flag) {
            config(['services.microsoft.test_mode' => $flag]);
            $this->get('/mstest')->assertNotFound();
            $this->post('/mstest', ['email' => 'synthetic@tabletopgaymers.org'])->assertNotFound();
        }
        config(['services.microsoft.test_mode' => true]);
        $this->post('/mstest', ['email' => 'synthetic@tabletopgaymers.org'])->assertStatus(419);
        $this->get('/mstest')->assertOk()->assertSee('Sign-In')
            ->assertSee('name="_token"', escape: false);
        $this->assertDatabaseEmpty('users');
        $this->assertGuest();
    }

    public function test_only_exact_domain_addresses_can_start_a_test_session(): void
    {
        config(['services.microsoft.test_mode' => true]);

        foreach (['not-an-email', 'x@example.test', 'x@sub.tabletopgaymers.org', 'x@tabletopgaymers.org.example.test', 'x@nottabletopgaymers.org'] as $email) {
            $this->postJson('/mstest', ['email' => $email])->assertUnprocessable()
                ->assertJsonValidationErrors('email');
        }
        $this->assertDatabaseEmpty('users');
        $this->assertGuest();
    }

    public function test_case_variants_sign_into_a_separate_stub_and_rotate_the_session(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'synthetic+alias@tabletopgaymers.org';
        $real = $this->realOfficer($email, self::FIXED_ADMIN);
        $realProfile = $real->refresh()->getAttributes();
        $this->withSession(['state' => 'old-state', 'microsoft_sign_in_nonce' => 'old-nonce', 'code_verifier' => 'old-verifier']);
        $oldSession = session()->getId();
        $oldToken = session()->token();

        $this->post('/mstest', ['email' => strtoupper($email)])
            ->assertStatus(303)->assertRedirectToRoute('admin.home')
            ->assertSessionMissing('state')->assertSessionMissing('microsoft_sign_in_nonce')
            ->assertSessionMissing('code_verifier');
        $test = User::where('microsoft_test_email', $email)->sole();
        $this->assertAuthenticatedAs($test);
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertNotSame($oldToken, session()->token());
        $this->assertSame('TEST synthetic+alias', $test->name);
        $this->assertSame($email, $test->email);
        $this->assertNull($test->microsoft_tenant_id);
        $this->assertNull($test->microsoft_object_id);
        $this->assertTrue($test->isOfficer());
        $this->assertFalse($test->isFixedAdministrator());
        $this->assertFalse($test->isConventionManager());
        $this->assertSame($realProfile, $real->refresh()->getAttributes());
        $this->assertTrue($real->isFixedAdministrator());

        $test->update(['name' => 'Stale display name']);
        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/mstest', ['email' => $email])->assertStatus(303);
        $this->assertAuthenticatedAs($test);
        $this->assertSame('TEST synthetic+alias', $test->refresh()->name);
        $this->assertDatabaseCount('users', 2);
        $this->withCookie(config('session.cookie'), session()->getId())->get('/admin')->assertOk();

        config(['services.microsoft.test_mode' => false]);
        $this->get('/admin')->assertForbidden();
        $this->assertNotContains($test->id, User::officers()->pluck('id'));
        $this->post('/sign-out')->assertRedirectToRoute('signed-out');
        $this->assertGuest();
    }

    public function test_managers_can_manage_stubs_and_stub_managers_cannot_change_real_roles(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $fixed = $this->realOfficer('fixed@tabletopgaymers.org', self::FIXED_ADMIN);
        $realManager = $this->realOfficer('manager@tabletopgaymers.org', (string) Str::uuid());
        $realManager->forceFill(['is_convention_manager' => true])->save();
        $realOfficer = $this->realOfficer('officer@tabletopgaymers.org', (string) Str::uuid());
        $this->post('/mstest', ['email' => 'first@tabletopgaymers.org'])->assertStatus(303);
        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/mstest', ['email' => 'second@tabletopgaymers.org'])->assertStatus(303);
        $first = User::where('microsoft_test_email', 'first@tabletopgaymers.org')->sole();
        $second = User::where('microsoft_test_email', 'second@tabletopgaymers.org')->sole();
        $this->get(route('admin.convention-managers.index'))->assertForbidden();

        $this->actingAs($realManager)->get(route('admin.convention-managers.index'))
            ->assertOk()->assertSee('TEST first')->assertSee('TEST second');
        $this->patch(route('admin.convention-managers.update', $first), ['granted' => true])->assertStatus(303);

        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/mstest', ['email' => 'FIRST@TABLETOPGAYMERS.ORG'])->assertStatus(303);
        $this->assertAuthenticatedAs($first);
        $this->get(route('admin.convention-managers.index'))
            ->assertOk()->assertSee('TEST second')->assertDontSee($realManager->email);
        foreach ([$fixed, $realManager, $realOfficer, $first] as $target) {
            $this->patch(route('admin.convention-managers.update', $target), ['granted' => ! $target->is_convention_manager])
                ->assertForbidden();
        }
        $this->patch(route('admin.convention-managers.update', $second), ['granted' => true])->assertStatus(303);
        $this->assertTrue($second->refresh()->isConventionManager());
        $this->patch(route('admin.convention-managers.update', $second), ['granted' => false])->assertStatus(303);
        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/mstest', ['email' => $second->email])->assertStatus(303);
        $this->assertAuthenticatedAs($second);
        $this->get(route('admin.convention-managers.index'))->assertForbidden();
        $this->assertDatabaseCount('convention_manager_changes', 3);
        $this->assertTrue($fixed->refresh()->isFixedAdministrator());
        $this->assertTrue($realManager->refresh()->isConventionManager());
        $this->assertFalse($realOfficer->refresh()->isConventionManager());
    }

    private function realOfficer(string $email, string $objectId): User
    {
        return User::factory()->create([
            'email' => $email,
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => $objectId,
        ]);
    }
}
