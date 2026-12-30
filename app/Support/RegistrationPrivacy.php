<?php

namespace App\Support;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RegistrationPrivacy
{
    private static function applies(Request $request): bool
    {
        return $request->is('/', 'registrations', 'registrations/thank-you', 'registrations/thank-you/newsletter',
            'auth/microsoft/callback', 'admin/hero-recovery', 'admin/hero-recovery/*');
    }

    /** The kernel has rendered even session, validation and authorization failures by this point. */
    public static function protect(RequestHandled $event): void
    {
        if (self::applies($event->request)) {
            $event->response->headers->set('Cache-Control', 'private, no-store');
            $event->response->headers->set('Referrer-Policy', 'no-referrer');
        }
    }

    /** Suppress the default exception context, which may contain SQL bindings or callback parameters. */
    public static function report(Throwable $error): ?bool
    {
        if (! app()->bound('request') || (app()->runningInConsole() && ! request()->route()) || ! self::applies(request())) {
            return null;
        }

        Log::error('Signup request failed.', [
            'route' => request()->route()?->getName(),
            'type' => get_class($error),
            'line' => $error->getLine(),
        ]);

        return false;
    }
}
