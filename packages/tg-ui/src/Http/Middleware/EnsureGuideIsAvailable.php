<?php

namespace TabletopGaymers\Ui\Http\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGuideIsAvailable
{
    public static function allows(Application $app): bool
    {
        $config = $app->make('config');

        return (bool) $config->get('tg-ui.guide.enabled')
            && $app->environment($config->get('tg-ui.guide.environments'));
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::allows(app()), 404);

        return $next($request);
    }
}
