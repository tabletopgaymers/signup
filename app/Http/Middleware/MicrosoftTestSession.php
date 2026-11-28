<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class MicrosoftTestSession
{
    // The alias also marks the authentication method, even when the user row belongs to Entra.
    public const DISPLAY_NAME = 'microsoft_test_name';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->has(self::DISPLAY_NAME) && ! User::microsoftTestModeEnabled()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $next($request);
    }
}
