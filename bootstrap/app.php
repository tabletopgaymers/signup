<?php

use App\Http\Middleware\MicrosoftTestSession;
use App\Http\Middleware\RequireMicrosoftTestMode;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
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

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
