<?php

namespace App\Http\Controllers;

use App\Actions\SignInMicrosoftOfficer;
use App\Http\Middleware\MicrosoftTestSession;
use App\Services\StaffMicrosoftProvider;
use GuzzleHttp\Client;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class MicrosoftSignInController extends Controller
{
    public function show(Request $request): Response
    {
        $preparation = config('release.preparation_id');
        $runtimePreparation = Env::getRepository()->get('APP_PREPARATION_ID');
        $releaseCopy = app()->environment('stage') && $request->is('login')
            && ($runtimePreparation === null || $runtimePreparation === $preparation)
            && is_string($preparation) && preg_match('/\A[0-9a-f]{32}\z/', $preparation) ? $preparation : null;

        return response()->view('auth.sign-in', ['ready' => $this->isConfigured(), 'releaseCopy' => $releaseCopy])
            ->header('Cache-Control', 'no-store');
    }

    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->failed('Microsoft sign-in is unavailable.');
        }

        $nonce = Str::random(64);
        $request->session()->put('microsoft_sign_in_nonce', $nonce);

        return $this->provider()->with(['nonce' => $nonce, 'prompt' => 'select_account'])->redirect()
            ->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, SignInMicrosoftOfficer $signIn): RedirectResponse
    {
        $expectedState = $request->session()->get('state');
        $callbackState = $request->query('state');

        // Socialite consumes state when redeeming a code. Ignore stale callbacks
        // before they can clear the current attempt's state, nonce, or verifier.
        if (! is_string($expectedState) || $expectedState === ''
            || ! is_string($callbackState) || ! hash_equals($expectedState, $callbackState)) {
            return $this->failed();
        }

        $nonce = $request->session()->pull('microsoft_sign_in_nonce');

        try {
            if (! $this->isConfigured() || ! is_string($nonce) || $request->query('error') !== null) {
                return $this->failed();
            }

            $claims = $this->provider()->verifiedClaims();
            $officer = $signIn->handle($claims, $nonce);
            if ($officer === null) {
                return $this->failed('Sign in with a member account from the Tabletop Gaymers Microsoft tenant.');
            }

            Auth::guard('web')->login($officer);
            $request->session()->forget(MicrosoftTestSession::DISPLAY_NAME);
            $request->session()->regenerate(true);

            return redirect()->route('admin.home')->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (Throwable) {
            // Provider exceptions may contain credentials or token material. Record only the failure category.
            Log::notice('Microsoft officer sign-in could not complete.');

            return $this->failed();
        } finally {
            $request->session()->forget(['state', 'code_verifier']);
        }
    }

    public function logout(Request $request): RedirectResponse
    {
        $testSignIn = $request->session()->has(MicrosoftTestSession::DISPLAY_NAME)
            || $request->user('web')?->isMicrosoftTestUser();
        if ($testSignIn) {
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            Auth::guard('web')->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $returnTo = config('services.microsoft.post_logout_redirect');
        if (! $testSignIn && $this->isConfigured() && is_string($returnTo) && $returnTo === route('signed-out')) {
            return redirect()->away($this->provider()->getLogoutUrl($returnTo));
        }

        return redirect()->route('signed-out');
    }

    private function provider(): StaffMicrosoftProvider
    {
        // Build a fresh adapter for each request so its token and PKCE state cannot carry between callbacks.
        return Socialite::forgetDrivers()->driver('microsoft')->enablePKCE()
            ->setScopes(['openid', 'profile'])
            ->setHttpClient(app()->makeWith(Client::class, ['config' => [
                'connect_timeout' => 3,
                'timeout' => 8,
                'allow_redirects' => false,
            ]]));
    }

    private function isConfigured(): bool
    {
        $tenant = config('services.microsoft.tenant');
        $client = config('services.microsoft.client_id');

        return is_string($tenant) && Str::isUuid($tenant)
            && is_string($client) && Str::isUuid($client)
            && filled(config('services.microsoft.client_secret'))
            && filled(config('services.microsoft.redirect'));
    }

    private function failed(string $message = 'Microsoft sign-in could not be completed. Please try again.'): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['microsoft' => $message])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
