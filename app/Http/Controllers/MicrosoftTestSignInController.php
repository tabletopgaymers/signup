<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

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
        $email = Str::lower($validated['email']);
        $localPart = substr($email, 0, strrpos($email, '@'));

        // The unique stub key is separate from both the mutable profile email and the Entra identity.
        $user = User::updateOrCreate(['microsoft_test_email' => $email], [
            'email' => $email,
            'name' => 'TEST '.$localPart,
        ]);

        // Discard any pending Microsoft OAuth attempt before switching to the test identity.
        $request->session()->invalidate();
        Auth::guard('web')->login($user);

        return redirect()->route('admin.home', status: 303)->header('Cache-Control', 'no-store');
    }
}
