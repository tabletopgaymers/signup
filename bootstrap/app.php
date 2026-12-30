<?php

use App\Http\Middleware\MicrosoftTestSession;
use App\Http\Middleware\RequireMicrosoftTestMode;
use App\Support\RegistrationPrivacy;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Env;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The disabled test endpoint returns 404 before session and CSRF handling.
        $middleware->prependToPriorityList(StartSession::class, RequireMicrosoftTestMode::class);
        $middleware->web(append: [MicrosoftTestSession::class]);
        $middleware->appendToPriorityList(StartSession::class, MicrosoftTestSession::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['cf-turnstile-response']);
        $exceptions->report(RegistrationPrivacy::report(...));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// Stop a copied release before service providers can act on a mismatched environment.
$app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
    $configured = $app['config']->get('app.env');
    $runtime = Env::getRepository()->get('APP_ENV');
    $preparation = Env::getRepository()->get('APP_PREPARATION_ID');
    $effective = $app->environment();
    $stageBoundary = in_array('stage', [$configured, $runtime, $effective], true);
    $cacheMismatch = $app->make('config_loaded_from_cache') && $runtime !== null && $stageBoundary
        && ($runtime !== $configured || $runtime !== $effective);
    $misplacedPreparation = $preparation !== null && $preparation !== ''
        && ($configured !== 'stage' || $effective !== 'stage');

    if ($cacheMismatch || $misplacedPreparation) {
        throw new RuntimeException('Signup release environment verification failed.');
    }
});

return $app;
