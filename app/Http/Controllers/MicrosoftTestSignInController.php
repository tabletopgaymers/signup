<?php

namespace App\Http\Controllers;

use App\Http\Middleware\MicrosoftTestSession;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class MicrosoftTestSignInController extends Controller
{
    public function show(): Response
    {
        return response()->view('auth.microsoft-test')->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['bail', 'required', 'string', 'max:254', 'email:rfc', 'regex:/@tabletopgaymers\.org\z/i'],
        ], ['email.regex' => 'Enter a Tabletop Gaymers email address.']);
        $email = User::normalizeMicrosoftTestEmail($validated['email']);
        $localPart = substr($email, 0, strrpos($email, '@'));
        $displayName = 'TEST '.$localPart;
        $matches = User::microsoftOfficersMatchingTestEmail($email)->take(2)->collect();
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['email' => 'This address matches more than one officer account.']);
        }

        // Keep the genuine account intact. A fallback stub keeps its own identity and role history.
        $user = $matches->first() ?? User::updateOrCreate(['microsoft_test_email' => $email], [
            'email' => $email,
            'name' => $displayName,
        ]);

        // Discard any pending Microsoft OAuth attempt before switching to the test identity.
        $request->session()->invalidate();
        Auth::guard('web')->login($user);
        $request->session()->put(MicrosoftTestSession::DISPLAY_NAME, $displayName);

        return redirect()->route('admin.home', status: 303)->header('Cache-Control', 'no-store');
    }
}
