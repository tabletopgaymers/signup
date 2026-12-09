<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficerAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    private const FIXED = 'daf0bd84-f56e-432d-ac0e-58bb958ee334';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.microsoft.tenant' => self::TENANT,
            'services.microsoft.bootstrap_tenant_id' => self::TENANT,
            'services.microsoft.bootstrap_object_id' => self::FIXED,
        ]);
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_anonymous_and_legacy_users_cannot_open_staff_pages_or_direct_downloads(): void
    {
        $routes = ['/admin', '/admin/registrations', '/admin/registrations.csv', '/admin/convention-managers'];
        foreach ($routes as $path) {
            $this->get($path)->assertRedirectToRoute('login');
        }

        $this->actingAs(User::factory()->create());
        foreach ($routes as $path) {
            $this->get($path)->assertForbidden();
        }
    }

    public function test_officer_can_browse_repeat_registrations_and_download_spreadsheet_safe_csv(): void
    {
        $this->actingAs($this->officer());
        $this->register('Earlier', 'A plain note', now('UTC')->subMinute());
        $this->register('Later', " \t=1+1,\n\"quoted\"", now('UTC'));

        $this->get('/admin')->assertOk()->assertSee('Browse registrations')->assertDontSee('Manage access');
        $this->get('/admin/registrations')->assertOk()->assertSeeInOrder(['Later', 'Earlier']);
        $this->get('/admin/convention-managers')->assertForbidden();

        $response = $this->get('/admin/registrations.csv')->assertOk()->assertDownload('registrations.csv');
        $file = fopen('php://temp', 'w+');
        fwrite($file, $response->streamedContent());
        rewind($file);
        $header = fgetcsv($file, escape: '');
        $later = fgetcsv($file, escape: '');
        $earlier = fgetcsv($file, escape: '');
        $this->assertSame(['Accepted at (UTC)', 'First name', 'Last name', 'Email', 'Newsletter requested', 'Where did you hear about us?', 'Referral Other detail', 'What led you here?', 'Source Other detail', 'Comments'], $header);
        $this->assertSame('Later', $later[1]);
        $this->assertSame('Earlier', $earlier[1]);
        $this->assertSame($earlier[3], $later[3]);
        $this->assertSame("' \t=1+1,\n\"quoted\"", $later[9]);
        $this->assertFalse(fgetcsv($file, escape: ''));
        fclose($file);
    }


    public function test_staff_shell_shows_profile_and_release_metadata_in_stage_and_production(): void
    {
        $commit = str_repeat('a', 40);
        config(['release.branch' => 'release-check', 'release.revision' => $commit, 'release.indicator' => false]);
        $this->actingAs($this->officer()->fill(['name' => 'Synthetic Officer']));

        $this->app->instance('env', 'stage');
        config(['app.env' => 'stage', 'release.preparation_id' => null]);
        $stage = $this->get('/admin')->assertOk()
            ->assertSee('Synthetic Officer')
            ->assertSee('id="app-account"', escape: false)
            ->assertSeeInOrder(['TG Signup</a>', 'Administration</a>'], escape: false)
            ->assertSee('app-footer-environment app-environment-stage', escape: false)
            ->assertSee('Stage Testing')
            ->assertDontSee('Manage access');

        $document = new \DOMDocument;
        $document->loadHTML($stage->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $copy = $xpath->evaluate('string(//footer//*[@data-release-footer]//button[@aria-label="Copy Git version information"]/@data-release-copy)');
        $expected = "Git Repo: tabletopgaymers/signup\nBranch: release-check\nCommit: $commit\nShort: aaaaaaa";
        $this->assertSame($expected, $copy);
        $stage->assertDontSee('Copy Preparation ID');

        $preparation = str_repeat('c2', 16);
        config(['release.preparation_id' => $preparation]);
        $prepared = $this->get('/admin')->assertOk()->assertSee('app-footer-with-preparation', escape: false);
        $document->loadHTML($prepared->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $this->assertSame($preparation, $xpath->evaluate('string(//footer//button[@aria-label="Copy Preparation ID"]/@data-release-copy)'));
        $this->assertSame("$expected\nPreparation ID: $preparation", $xpath->evaluate('string(//footer//button[@aria-label="Copy Git version information"]/@data-release-copy)'));

        $this->app->instance('env', 'production');
        config(['app.env' => 'production']);
        $this->get('/admin/registrations')->assertOk()
            ->assertSee('release-check · aaaaaaa')
            ->assertSee('Synthetic Officer')
            ->assertDontSee('app-footer-environment', escape: false)
            ->assertDontSee('Stage Testing')
            ->assertDontSee('Copy Preparation ID');

        $this->app->instance('env', 'development');
        config(['app.env' => 'development']);
        $this->get('/admin')->assertOk()
            ->assertSee('app-footer-environment app-environment-development', escape: false)
            ->assertSee('release-check · aaaaaaa')
            ->assertDontSee('Copy Preparation ID');
    }

    public function test_role_changes_recheck_the_database_and_preserve_the_fixed_administrator(): void
    {
        $fixed = $this->officer(self::FIXED);
        $manager = $this->officer();
        $candidate = $this->officer();
        $this->loginAs($candidate);
        $this->get('/admin/convention-managers')->assertForbidden();
        $this->patch(route('admin.convention-managers.update', $manager), ['granted' => '1'])->assertForbidden();

        $this->loginAs($fixed);
        $this->get('/admin/convention-managers')->assertOk()->assertSee('Fixed administrator');
        $this->patch(route('admin.convention-managers.update', $manager), ['granted' => '1'])->assertStatus(303);
        $this->patch(route('admin.convention-managers.update', $manager), ['granted' => '1'])->assertStatus(303);
        $this->assertDatabaseCount('convention_manager_changes', 1);

        $this->loginAs($manager);
        $this->get('/admin/convention-managers')->assertOk();
        $this->patch(route('admin.convention-managers.update', $fixed), ['granted' => '0'])->assertForbidden();
        $this->patch(route('admin.convention-managers.update', $manager), ['granted' => '0'])->assertForbidden();
        $this->patch(route('admin.convention-managers.update', $candidate), ['granted' => '1'])->assertStatus(303);

        $this->loginAs($candidate);
        $this->get('/admin/convention-managers')->assertOk();
        $this->loginAs($fixed);
        $this->patch(route('admin.convention-managers.update', $candidate), ['granted' => '0'])->assertStatus(303);

        $this->loginAs($candidate);
        $this->get('/admin/convention-managers')->assertForbidden();
        $this->get('/admin/registrations.csv')->assertOk();

        $this->assertTrue($fixed->fresh()->isConventionManager());
        $this->assertDatabaseCount('convention_manager_changes', 3);
        $this->assertDatabaseHas('convention_manager_changes', [
            'target_user_id' => $candidate->id, 'acting_user_id' => $manager->id, 'granted' => true,
        ]);
        $this->assertDatabaseHas('convention_manager_changes', [
            'target_user_id' => $candidate->id, 'acting_user_id' => $fixed->id, 'granted' => false,
        ]);
    }

    private function loginAs(User $user): void
    {
        $sessionKey = Auth::guard('web')->getName();
        session()->put($sessionKey, $user->id);
        session()->save();
        Auth::forgetGuards();
    }

    private function officer(?string $object = null): User
    {
        return User::factory()->create([
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => $object ?? (string) Str::uuid(),
        ]);
    }

    private function register(string $firstName, string $comments, mixed $accepted): void
    {
        Registration::create([
            'submission_attempt_id' => (string) Str::uuid(),
            'first_name' => $firstName, 'last_name' => 'Sample', 'email' => 'repeat@example.test',
            'email_key' => 'repeat@example.test', 'newsletter' => false, 'comments' => $comments,
            'accepted_at' => $accepted,
        ]);
    }
}
