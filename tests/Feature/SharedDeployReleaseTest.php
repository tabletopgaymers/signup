<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Support\StageRehearsal;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Env;
use RuntimeException;
use Tests\TestCase;

class SharedDeployReleaseTest extends TestCase
{
    public function test_release_info_requires_exact_identity_and_is_available_only_on_stage_and_production(): void
    {
        $commit = str_repeat('cab1', 10);
        config(['release.branch' => 'main', 'release.revision' => $commit, 'release.preparation_id' => str_repeat('a', 32)]);

        foreach (['stage', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            $response = $this->get('/release-info')->assertOk()->assertExactJson([
                'schema_version' => 1, 'app' => 'signup', 'environment' => $environment,
                'branch' => 'main', 'commit' => $commit,
            ]);
            $this->assertContains('no-store', explode(', ', $response->headers->get('Cache-Control')));
        }

        foreach (['local', 'development', 'testing'] as $environment) {
            $this->app->instance('env', $environment);
            $this->get('/release-info')->assertNotFound();
        }

        $this->app->instance('env', 'stage');
        foreach ([null, strtoupper($commit), str_repeat('0', 40), substr($commit, 0, 7)] as $invalid) {
            config(['release.revision' => $invalid]);
            $this->get('/release-info')->assertServiceUnavailable();
        }
        config(['release.branch' => '  ', 'release.revision' => $commit]);
        $this->get('/release-info')->assertServiceUnavailable();
    }

    public function test_coordinator_inputs_are_atomic_and_portable_to_the_cached_config(): void
    {
        $commit = str_repeat('cab1', 10);
        $legacy = str_repeat('f', 40);
        $preparation = str_repeat('a1', 16);
        $variables = [
            'APP_BRANCH' => 'feature/shared',
            'APP_REVISION' => $commit,
            'APP_PREPARATION_ID' => $preparation,
            'APP_RELEASE_BRANCH' => 'legacy',
            'APP_RELEASE_REVISION' => $legacy,
        ];
        $release = $this->withVariables($variables, fn () => require config_path('release.php'));
        $this->assertSame(['feature/shared', $commit, $preparation], [$release['branch'], $release['revision'], $release['preparation_id']]);

        $this->app->instance('env', 'stage');
        foreach ([
            ['APP_BRANCH' => null],
            ['APP_REVISION' => null],
            ['APP_BRANCH' => '', 'APP_REVISION' => 'null'],
        ] as $partial) {
            config(['release' => $this->withVariables(array_replace($variables, $partial), fn () => require config_path('release.php'))]);
            $this->get('/release-info')->assertServiceUnavailable();
        }

        $fallback = $this->withVariables(array_replace($variables, ['APP_BRANCH' => null, 'APP_REVISION' => null]),
            fn () => require config_path('release.php'));
        $this->assertSame(['legacy', $legacy], [$fallback['branch'], $fallback['revision']]);

        $cached = $this->bootstrapCached('stage', 'stage', $preparation, $release);
        (new AppServiceProvider($cached))->register();
        $this->assertTrue($cached->make('config_loaded_from_cache'));
        $this->assertFalse($cached['config']->get('services.mailchimp.enabled'));
        config(['release' => $cached['config']->get('release')]);
        $this->get('/release-info')->assertOk()->assertJsonPath('commit', $commit);
    }

    public function test_production_release_file_is_authoritative_only_when_present_in_production(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'signup-release-'.bin2hex(random_bytes(8));
        $original = base_path();
        $config = config_path('release.php');
        $path = $root.DIRECTORY_SEPARATOR.'.tg-release.json';
        $commit = str_repeat('ab', 20);
        $json = '{"revision":"'.$commit.'","branch":"main"}';
        $read = fn (array $variables = []) => $this->withVariables($variables + [
            'APP_ENV' => 'production', 'APP_BRANCH' => 'coordinator', 'APP_REVISION' => str_repeat('c', 40),
            'APP_RELEASE_BRANCH' => 'legacy', 'APP_RELEASE_REVISION' => str_repeat('d', 40),
            'APP_PREPARATION_ID' => str_repeat('e', 32),
        ], fn () => require $config);

        $this->app->instance('env', 'production');
        $assertUnavailable = function () use ($read): void {
            $release = $read();
            $this->assertNull($release['branch']);
            $this->assertNull($release['revision']);
            config(['release' => $release]);
            $this->get('/release-info')->assertServiceUnavailable();
        };

        mkdir($root);
        try {
            $this->app->setBasePath($root);
            $this->assertSame('coordinator', $read()['branch']);
            $this->assertSame('legacy', $read(['APP_BRANCH' => null, 'APP_REVISION' => null])['branch']);
            file_put_contents($path, $json."\n");
            $release = $read();
            $this->assertSame(['main', $commit, null], [$release['branch'], $release['revision'], $release['preparation_id']]);
            foreach (['', 'null', '[]', substr($json, 1), '{"branch":"main"}',
                str_replace('main', 'feature', $json), str_replace($commit, strtoupper($commit), $json),
                str_replace($commit, str_repeat('0', 40), $json), str_replace($commit, 'abcdef0', $json),
                str_replace('"'.$commit.'"', '123', $json),
                '{"branch":"wrong",'.substr($json, 1), '{"revision":"wrong",'.substr($json, 1),
                '{"extra":true,'.substr($json, 1),
            ] as $invalid) {
                file_put_contents($path, $invalid);
                $assertUnavailable();
            }
            foreach (['local', 'stage'] as $environment) {
                $this->assertSame('coordinator', $read(['APP_ENV' => $environment])['branch']);
            }
            unlink($path);
            mkdir($path);
            $assertUnavailable();
            rmdir($path);
            if (@symlink($root.DIRECTORY_SEPARATOR.'missing', $path)) {
                $assertUnavailable();
            }
        } finally {
            $this->app->setBasePath($original);
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public function test_bootstrap_rejects_a_stage_boundary_cache_mismatch_before_providers(): void
    {
        foreach ([
            ['production', 'stage', null],
            ['production', null, str_repeat('8', 32)],
            ['production', 'production', 'malformed-preparation'],
            ['stage', 'production', null],
        ] as [$cached, $runtime, $preparation]) {
            try {
                $this->bootstrapCached($cached, $runtime, $preparation);
                $this->fail('A mismatched Stage environment reached provider bootstrap.');
            } catch (RuntimeException $failure) {
                $this->assertSame('Signup release environment verification failed.', $failure->getMessage());
            }
        }
        $this->assertSame('production', $this->bootstrapCached('production', 'production', null)->environment());
    }

    public function test_preparation_marker_is_stage_login_only_and_runtime_input_also_blocks_stale_rehearsal(): void
    {
        $this->withoutVite();
        $this->app->instance('env', 'stage');
        $valid = str_repeat('a1', 16);
        $attribute = 'data-release-copy';
        $marker = $attribute.'="'.$valid.'"';
        $preparationControl = 'Copy Preparation ID';
        config(['stage-rehearsal.run' => 'fixture', 'stage-rehearsal.reservation' => 'fixture-reservation']);

        foreach ([null, '', 'malformed', strtoupper($valid), $valid] as $preparation) {
            config(['release.preparation_id' => $preparation]);
            $response = $this->get('/login')->assertOk()->assertSee('Copy Git version information');
            if ($preparation === $valid) {
                $response->assertSee($marker, escape: false)->assertSee($preparationControl);
            } else {
                $response->assertDontSee($preparationControl);
            }
        }
        foreach (['', 'malformed', str_repeat('b2', 16)] as $runtimePreparation) {
            $this->withVariables(['APP_PREPARATION_ID' => $runtimePreparation],
                fn () => $this->get('/login')->assertOk()->assertDontSee($preparationControl));
        }
        $this->withVariables(['APP_PREPARATION_ID' => $valid],
            fn () => $this->get('/login')->assertOk()->assertSee($marker, escape: false)->assertSee($preparationControl));
        $this->get('/sign-in')->assertOk()
            ->assertSee('Copy Git version information')
            ->assertDontSee($preparationControl)
            ->assertDontSee($marker, escape: false);
        $this->app->instance('env', 'production');
        $this->get('/login')->assertOk()->assertDontSee($preparationControl);

        $this->app->instance('env', 'stage');
        config(['release.preparation_id' => null, 'stage-rehearsal.capture_enabled' => true]);
        $this->assertSame('fixture', StageRehearsal::run());
        $this->withVariables(['APP_PREPARATION_ID' => 'malformed-runtime-marker'], function (): void {
            $this->assertNull(StageRehearsal::run());
            $this->assertFalse(StageRehearsal::captureRequested());
        });
    }

    /** Boot the real configuration hook from a temporary cache containing only synthetic settings. */
    private function bootstrapCached(string $environment, ?string $runtime, ?string $preparation, array $release = []): Application
    {
        $path = tempnam(sys_get_temp_dir(), 'signup-release-cache-');
        if ($path === false) {
            throw new RuntimeException('Could not reserve an isolated test config cache.');
        }
        try {
            file_put_contents($path, '<?php return '.var_export([
                'app' => ['env' => $environment, 'timezone' => 'UTC'],
                'release' => $release,
                'services' => ['mailchimp' => ['enabled' => true]],
            ], true).';');

            $cached = (require base_path('bootstrap/app.php'))->addAbsoluteCachePathPrefix(dirname($path).DIRECTORY_SEPARATOR);
            $this->withVariables(['APP_CONFIG_CACHE' => $path, 'APP_ENV' => $runtime, 'APP_PREPARATION_ID' => $preparation],
                fn () => $cached->bootstrapWith([LoadConfiguration::class]));

            return $cached;
        } finally {
            Application::setInstance($this->app);
            unlink($path);
        }
    }

    /** Inject synthetic coordinator values without modifying an environment file or the app's cache. */
    private function withVariables(array $values, callable $callback): mixed
    {
        $previous = [];
        try {
            foreach ($values as $name => $value) {
                $previous[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
                putenv($value === null ? $name : $name.'='.$value);
                unset($_ENV[$name], $_SERVER[$name]);
                if ($value !== null) {
                    $_ENV[$name] = $_SERVER[$name] = $value;
                }
                $this->assertSame($value, Env::getRepository()->get($name));
            }

            return $callback();
        } finally {
            foreach ($previous as $name => [$process, $env, $server]) {
                putenv($process === false ? $name : $name.'='.$process);
                unset($_ENV[$name], $_SERVER[$name]);
                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
            }
        }
    }
}
