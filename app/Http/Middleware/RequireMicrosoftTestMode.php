<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireMicrosoftTestMode
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(User::microsoftTestModeEnabled(), 404);

        return $next($request);
    }
}
