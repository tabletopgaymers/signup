<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StarterTest extends TestCase
{
    public function test_home_and_health_are_available(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->withoutVite();
        $this->get('/')->assertOk()->assertSee('Register Your Ribbon');
        $this->get('/up')->assertOk();
        $this->get('/_setup/database')->assertNotFound();
    }

    public function test_release_indicator_defaults_and_revision_disclosure(): void
    {
        config(['release.branch' => 'main', 'release.revision' => str_repeat('a', 40)]);

        foreach (['local' => 'LOCAL', 'development' => 'REMOTE DEV', 'production' => null] as $env => $label) {
            $this->app->instance('env', $env);
            $markup = Blade::render('<x-release-indicator />');

            if ($label === null) {
                $this->assertStringNotContainsString('<footer', $markup);
            } else {
                $this->assertStringContainsString("<summary>{$label}</summary>", $markup);
                $this->assertStringContainsString('main', $markup);
                $this->assertStringContainsString('aaaaaaa', $markup);
            }
        }
    }

    public function test_database_check_accepts_only_the_expected_disposable_target(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'template-db-');

        try {
            config(['database.connections.sqlite.database' => $path]);
            DB::purge('sqlite');

            $this->artisan('setup:verify-database', [
                '--driver' => 'sqlite',
                '--database' => $path,
            ])->expectsOutput('Database target verified.')->assertSuccessful();

            $this->artisan('setup:verify-database', [
                '--driver' => 'sqlite',
                '--database' => $path.'-wrong',
            ])->assertFailed();
        } finally {
            DB::disconnect('sqlite');
            unlink($path);
        }
    }
}
