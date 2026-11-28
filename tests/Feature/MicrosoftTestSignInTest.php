<?php

namespace Tests\Feature;

use App\Http\Middleware\MicrosoftTestSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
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

    public function test_development_allows_test_sign_in_with_a_valid_csrf_token(): void
    {
        $this->app->instance('env', 'development');
        config(['services.microsoft.test_mode' => true]);
        $email = 'officer@tabletopgaymers.org';
        $officer = $this->realOfficer($email, (string) Str::uuid());

        $this->get('/mstest')->assertOk();
        $this->post('/mstest', ['email' => $email, '_token' => session()->token()])
            ->assertStatus(303)->assertRedirectToRoute('admin.home');
        $this->assertAuthenticatedAs($officer);
        $this->useCurrentSessionCookie()->get('/admin')->assertOk();
    }

    public function test_production_blocks_test_sign_in_and_revokes_existing_test_sessions_even_with_the_flag_on(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'officer@tabletopgaymers.org';
        $officer = $this->realOfficer($email, self::FIXED_ADMIN);
        $this->post('/mstest', ['email' => $email])->assertStatus(303);
        $this->assertAuthenticatedAs($officer);
        $this->useCurrentSessionCookie()->get('/admin')->assertOk();

        $this->app->instance('env', 'production');
        Auth::forgetGuards();
        $this->get('/mstest')->assertNotFound();
        $this->post('/mstest', ['email' => $email])->assertNotFound();
        $this->get('/admin')->assertRedirectToRoute('login')
            ->assertSessionMissing(MicrosoftTestSession::DISPLAY_NAME);
        $this->assertGuest();
    }

    public function test_test_sign_in_prefers_the_fixed_admin_and_preserves_both_persisted_profiles(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'synthetic+alias@tabletopgaymers.org';
        $stub = $this->stubOfficer($email, 'Legacy duplicate');
        $stub->forceFill(['is_convention_manager' => true])->save();
        $real = $this->realOfficer(strtoupper($email), self::FIXED_ADMIN);
        $realProfile = $real->refresh()->getAttributes();
        $stubProfile = $stub->refresh()->getAttributes();
        $this->withSession(['state' => 'old-state', 'microsoft_sign_in_nonce' => 'old-nonce', 'code_verifier' => 'old-verifier']);
        $oldSession = session()->getId();
        $oldToken = session()->token();

        $this->post('/mstest', ['email' => strtoupper($email)])
            ->assertStatus(303)->assertRedirectToRoute('admin.home')
            ->assertSessionMissing('state')->assertSessionMissing('microsoft_sign_in_nonce')
            ->assertSessionMissing('code_verifier')
            ->assertSessionHas(MicrosoftTestSession::DISPLAY_NAME, 'TEST synthetic+alias');
        $this->assertAuthenticatedAs($real);
        $this->assertTrue($real->isFixedAdministrator());
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertNotSame($oldToken, session()->token());
        $this->assertSame($realProfile, $real->refresh()->getAttributes());
        $this->assertSame($stubProfile, $stub->refresh()->getAttributes());
        $this->assertDatabaseCount('users', 2);

        $this->useCurrentSessionCookie()->get('/admin')->assertOk()->assertSee('TEST synthetic+alias');
        $this->get(route('admin.convention-managers.index'))
            ->assertOk()->assertSee($real->name)->assertDontSee($stub->name);
        $this->patch(route('admin.convention-managers.update', $stub), ['granted' => false])->assertForbidden();
        $this->assertTrue($stub->refresh()->is_convention_manager);
    }

    public function test_ambiguous_genuine_matches_fail_closed_even_with_a_fallback(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'duplicate@tabletopgaymers.org';
        $this->realOfficer($email, (string) Str::uuid());
        $this->realOfficer(strtoupper($email), (string) Str::uuid());
        $this->stubOfficer($email, 'Legacy duplicate');

        $this->postJson('/mstest', ['email' => $email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 3);
        $this->assertCount(2, User::officers()->get());
    }

    public function test_a_legacy_stub_session_loses_officer_access_when_a_genuine_account_shadows_it(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'shadowed@tabletopgaymers.org';
        $stub = $this->stubOfficer($email, 'Legacy duplicate');
        $stub->forceFill(['is_convention_manager' => true])->save();
        $this->withSession([Auth::guard('web')->getName() => $stub->id]);
        $this->get('/admin/events')->assertOk()->assertSessionMissing(MicrosoftTestSession::DISPLAY_NAME);

        $real = $this->realOfficer($email, (string) Str::uuid());
        Auth::forgetGuards();
        $this->get('/admin')->assertForbidden();
        $this->get('/admin/events')->assertForbidden();

        $this->post('/mstest', ['email' => $email])->assertStatus(303);
        $this->assertAuthenticatedAs($real);
        $this->useCurrentSessionCookie()->get('/admin/events')->assertForbidden();
        $this->assertTrue($stub->refresh()->is_convention_manager);
    }

    public function test_fallback_reuses_the_stub_and_never_inherits_the_role_of_a_non_officer_with_the_same_address(): void
    {
        config(['services.microsoft.test_mode' => true, 'services.microsoft.tenant' => null]);
        $email = 'fallback@tabletopgaymers.org';
        $legacy = User::factory()->create(['email' => $email]);
        $legacy->forceFill(['is_convention_manager' => true])->save();

        $this->post('/mstest', ['email' => $email])->assertStatus(303);
        $stub = User::where('microsoft_test_email', $email)->sole();
        $this->assertAuthenticatedAs($stub);
        $this->assertTrue($stub->isOfficer());
        $this->assertFalse($stub->isConventionManager());
        $this->assertNull($stub->microsoft_tenant_id);
        $stub->update(['name' => 'Stale test name']);

        $this->useCurrentSessionCookie()->post('/mstest', ['email' => strtoupper($email)])->assertStatus(303);
        $this->assertAuthenticatedAs($stub);
        $this->assertSame('TEST fallback', $stub->refresh()->name);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_flag_off_revokes_previously_signed_in_test_sessions_for_genuine_users(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $email = 'fixed@tabletopgaymers.org';
        $fixed = $this->realOfficer($email, self::FIXED_ADMIN);
        $target = $this->realOfficer('target@tabletopgaymers.org', (string) Str::uuid());

        $this->post('/mstest', ['email' => $email])->assertStatus(303);
        $this->useCurrentSessionCookie()->get('/admin')->assertOk();
        config(['services.microsoft.test_mode' => false]);

        Auth::forgetGuards();
        $this->patch(route('admin.convention-managers.update', $target), ['granted' => true])
            ->assertRedirectToRoute('login')
            ->assertSessionMissing(MicrosoftTestSession::DISPLAY_NAME);
        $this->assertFalse($target->refresh()->isConventionManager());
        $this->assertDatabaseEmpty('convention_manager_changes');
        $this->assertGuest();
        $this->assertTrue($fixed->refresh()->isFixedAdministrator());

        config(['services.microsoft.test_mode' => true]);
        Auth::forgetGuards();
        // Replay the old cookie after re-enablement. The previous request destroyed that session.
        $this->get('/admin')->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_test_sign_out_is_local_for_a_matched_genuine_user(): void
    {
        config([
            'services.microsoft.test_mode' => true,
            'services.microsoft.client_id' => (string) Str::uuid(),
            'services.microsoft.client_secret' => 'synthetic-fixture',
            'services.microsoft.redirect' => route('microsoft.callback'),
            'services.microsoft.post_logout_redirect' => route('signed-out'),
        ]);
        $real = $this->realOfficer('officer@tabletopgaymers.org', (string) Str::uuid());
        $remember = $real->remember_token;

        $this->post('/mstest', ['email' => $real->email])->assertStatus(303);
        config(['services.microsoft.test_mode' => false]);
        $this->useCurrentSessionCookie()->post('/sign-out')->assertRedirectToRoute('signed-out')
            ->assertSessionMissing(MicrosoftTestSession::DISPLAY_NAME);
        $this->assertGuest();
        $this->assertSame($remember, $real->refresh()->remember_token);
    }

    public function test_standard_role_controls_and_audit_use_the_signed_in_account(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $fixed = $this->realOfficer('fixed@tabletopgaymers.org', self::FIXED_ADMIN);
        $manager = $this->realOfficer('manager@tabletopgaymers.org', (string) Str::uuid());
        $officer = $this->realOfficer('officer@tabletopgaymers.org', (string) Str::uuid());
        $stub = $this->stubOfficer('fallback@tabletopgaymers.org', 'TEST fallback');
        $shadowOfOfficer = $this->stubOfficer($officer->email, 'Legacy manager');
        $shadowOfOfficer->forceFill(['is_convention_manager' => true])->save();
        $this->post('/mstest', ['email' => $officer->email])->assertStatus(303);
        $this->assertAuthenticatedAs($officer);
        $this->useCurrentSessionCookie()->get(route('admin.convention-managers.index'))->assertForbidden();

        $this->post('/mstest', ['email' => $fixed->email])->assertStatus(303);
        $this->useCurrentSessionCookie()->patch(route('admin.convention-managers.update', $manager), ['granted' => true])->assertStatus(303);
        $this->assertDatabaseHas('convention_manager_changes', ['acting_user_id' => $fixed->id, 'target_user_id' => $manager->id, 'granted' => true]);

        $this->post('/mstest', ['email' => $manager->email])->assertStatus(303);
        $this->assertAuthenticatedAs($manager);
        $this->useCurrentSessionCookie()->get(route('admin.convention-managers.index'))
            ->assertOk()->assertSee($stub->name)->assertSee($officer->name)->assertDontSee($shadowOfOfficer->name);
        $this->patch(route('admin.convention-managers.update', $fixed), ['granted' => false])->assertForbidden();
        foreach ([$officer, $stub] as $target) {
            foreach ([true, false] as $granted) {
                $this->patch(route('admin.convention-managers.update', $target), compact('granted'))->assertStatus(303);
                $this->assertSame($granted, $target->refresh()->isConventionManager());
                $this->assertDatabaseHas('convention_manager_changes', ['acting_user_id' => $manager->id, 'target_user_id' => $target->id, 'granted' => $granted]);
            }
        }

        $this->patch(route('admin.convention-managers.update', $stub), ['granted' => true])->assertStatus(303);
        $this->post('/mstest', ['email' => $stub->email])->assertStatus(303);
        $this->assertAuthenticatedAs($stub);
        $this->useCurrentSessionCookie()->patch(route('admin.convention-managers.update', $manager), ['granted' => false])->assertStatus(303);
        $this->assertFalse($manager->refresh()->isConventionManager());
        $this->assertDatabaseHas('convention_manager_changes', ['acting_user_id' => $stub->id, 'target_user_id' => $manager->id, 'granted' => false]);
        $this->assertDatabaseCount('convention_manager_changes', 7);
    }

    private function stubOfficer(string $email, string $name): User
    {
        return User::create(['microsoft_test_email' => $email, 'email' => $email, 'name' => $name]);
    }

    private function useCurrentSessionCookie(): static
    {
        return $this->withCookie(config('session.cookie'), session()->getId());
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
