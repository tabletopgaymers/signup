<?php

namespace App\Http\Controllers;

use App\Actions\SubmitRegistration;
use App\Http\Requests\StoreRegistrationRequest;
use App\Models\Event;
use App\Models\Registration;
use App\Services\TurnstileVerification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class RegistrationController extends Controller
{
    public function create(Request $request, TurnstileVerification $turnstile): Response
    {
        $retry = $request->session()->hasOldInput();
        $previousAttempt = $request->old('submission_attempt_id');
        $attemptId = $retry && is_string($previousAttempt) && Str::isUuid($previousAttempt)
            ? $previousAttempt
            : (string) Str::uuid();
        $source = Registration::currentSourceKey($retry ? $request->old('source_key') : $request->query('source'));
        $events = Event::orderBy('start_date', 'desc')->orderBy('name')->orderBy('id')->get();
        $openGiveaways = Event::activeAt(now('UTC'))->where('giveaway_enabled', true)->whereNull('final_draw_id')->whereNull('retired_at')
            ->orderBy('name')->orderBy('id')->get();
        $showGiveaway = $openGiveaways->isNotEmpty() || ($retry && $request->old('giveaway_shown') === '1');
        $giveawayShown = $showGiveaway ? '1' : '0';
        $convention = $request->query('convention');
        $referral = $retry ? $request->old('referral') : (is_string($convention) ? $events->firstWhere('slug', $convention)?->id : null);
        $giveawayChoice = $request->old('giveaway_choice', match ($request->old('giveaway_answer')) {
            '1', 1, true => $request->old('selected_event_id'),
            '0', 0, false => '0',
            default => null,
        });

        return response()->view('registrations.create', [
            'attemptId' => $attemptId,
            'attemptSignature' => $this->signAttempt($request, $attemptId, $giveawayShown),
            'giveawayShown' => $giveawayShown,
            'events' => $events,
            'openGiveaways' => $openGiveaways,
            'referral' => is_scalar($referral) ? (string) $referral : '',
            'giveawayChoice' => is_string($giveawayChoice) || is_int($giveawayChoice) ? (string) $giveawayChoice : '',
            'selectedSource' => is_string($source) && isset(Registration::SOURCES[$source]) ? $source : '',
            'sources' => Registration::SOURCES,
            'newsletter' => ! $retry || (bool) $request->old('newsletter'),
            'turnstileReady' => $turnstile->isReady(),
            'turnstileTestMode' => $turnstile->isTestMode(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, SubmitRegistration $submit): RedirectResponse
    {
        $attemptId = $request->input('submission_attempt_id');
        $signature = $request->input('submission_attempt_signature');
        $giveawayShown = $request->input('giveaway_shown');

        abort_unless(is_string($attemptId) && Str::isUuid($attemptId) && is_string($signature)
            && in_array($giveawayShown, [null, '0', '1'], true)
            && hash_equals($this->signAttempt($request, $attemptId, $giveawayShown), $signature), 419);

        $saved = Registration::where('submission_attempt_id', $attemptId)->first();
        if ($saved === null) {
            $this->throttleNewSubmission($request);

            // Resolve the Form Request only for a new write. A saved POST can be replayed without a fresh token.
            $saved = $submit->handle($attemptId, app(StoreRegistrationRequest::class)->validated(), $request->user());
        }

        $receipt = [];
        $now = now()->timestamp;
        $expires = $saved->accepted_at->timestamp + 1800;
        if ($saved->newsletter && $expires > $now && config('services.mailchimp.enabled') === true) {
            // A valid POST already proves the attempt belongs to this session. Keep concurrent tabs
            // independent and cap both the receipt lifetime and the number stored in the session.
            $receipts = array_filter($request->session()->get('newsletter_receipts', []), fn (int $expiry) => $expiry > $now);
            unset($receipts[$attemptId]);
            $receipts[$attemptId] = $expires;
            $request->session()->put('newsletter_receipts', array_slice($receipts, -10, preserve_keys: true));
            $receipt = ['receipt' => $attemptId];
        }

        return redirect()->route('registrations.thank-you', $receipt, status: 303);
    }

    public function thankYou(Request $request): Response
    {
        $receipt = $this->boundNewsletterReceipt($request);

        return response()->view('registrations.thank-you', [
            'newsletterReceipt' => $receipt,
            'showNewsletterConfirmation' => $this->confirmationRequested($receipt),
        ], headers: ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function newsletterReceipt(Request $request): JsonResponse
    {
        return response()->json([
            'confirmation_requested' => $this->confirmationRequested($this->boundNewsletterReceipt($request)),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    /** Only a recent saved registration from this session is eligible for a confirmation receipt. */
    private function boundNewsletterReceipt(Request $request): ?string
    {
        $receipt = $request->query('receipt');

        return config('services.mailchimp.enabled') === true
            && is_string($receipt) && Str::isUuid($receipt)
            && ($request->session()->get('newsletter_receipts', [])[$receipt] ?? 0) > now()->timestamp
                ? $receipt
                : null;
    }

    private function confirmationRequested(?string $receipt): bool
    {
        return $receipt !== null && Registration::where('submission_attempt_id', $receipt)
            ->where('confirmation_requested', true)->exists();
    }

    private function throttleNewSubmission(Request $request): void
    {
        $key = 'registrations:submit:'.$request->ip();

        // File-cache increments are read/modify/write operations across sessions.
        try {
            Cache::store(config('cache.limiter'))->lock($key.':lock', 5)->block(2, function () use ($key): void {
                if (RateLimiter::increment($key) > 60) {
                    throw new TooManyRequestsHttpException(RateLimiter::availableIn($key));
                }
            });
        } catch (LockTimeoutException) {
            throw new TooManyRequestsHttpException(1);
        }
    }

    private function signAttempt(Request $request, string $attemptId, ?string $giveawayShown): string
    {
        // A form opened before Milestone 3 may still submit with the original signature.
        $message = $request->session()->token().':'.$attemptId;
        if ($giveawayShown !== null) {
            $message .= ':'.$giveawayShown;
        }

        return hash_hmac('sha256', $message, config('app.key'));
    }
}
