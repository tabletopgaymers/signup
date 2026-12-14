<?php

namespace App\Http\Controllers;

use App\Actions\SubmitRegistration;
use App\Http\Requests\StoreRegistrationRequest;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationResponse;
use App\Services\RegistrationMail;
use App\Services\TurnstileVerification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class RegistrationController extends Controller
{
    public function create(Request $request, TurnstileVerification $turnstile): Response
    {
        // Validation redirects to the bare form. A fresh Hero or QR link starts its own signed attempt.
        $previousAttempt = $request->query->has('source') || $request->query->has('convention')
            ? null
            : $this->signedAttemptId($request, $request->old());
        $retry = $previousAttempt !== null;
        if (! $retry) {
            // Blade fields read old() and the shared error bag independently of the view data.
            $request->flush();
            view()->share('errors', new ViewErrorBag);
        }
        $attemptId = $previousAttempt ?? (string) Str::uuid();
        $heroEntry = $retry ? $request->old('hero_entry') === '1' : $request->query('source') === 'hero';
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
            'emailEnabled' => RegistrationMail::enrolled(),
            'attemptId' => $attemptId,
            'attemptSignature' => $this->signAttempt($request, $attemptId, $giveawayShown, $heroEntry),
            'heroEntry' => $heroEntry,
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
        $attemptId = $this->signedAttemptId($request, $request->input());
        // A valid signature from another disclosure may replay a saved receipt only.
        $replayOnly = $attemptId === null;
        $attemptId ??= $this->signedAttemptId($request, $request->input(), true);
        abort_if($attemptId === null, 419);
        $heroEntry = $request->input('hero_entry') === '1';

        $saved = Registration::where('submission_attempt_id', $attemptId)->first();
        if ($saved === null) {
            abort_if($replayOnly, 419);
            $this->throttleNewSubmission($request);

            // Resolve the Form Request only for a new write. A saved POST can be replayed without a fresh token.
            $saved = $submit->handle($attemptId, app(StoreRegistrationRequest::class)->validated(), $request->user(), $heroEntry);
        }

        // The new flow never issues a public status handle, including for replays after capture is disabled.
        if (RegistrationResponse::captureEnabled() || ($saved->newsletter && $saved->response()->exists())) {
            return redirect()->route('registrations.thank-you', status: 303)->header('Cache-Control', 'private, no-store');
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
        $receipt = RegistrationResponse::captureEnabled() ? null : $this->boundNewsletterReceipt($request);

        return response()->view('registrations.thank-you', [
            'emailEnabled' => RegistrationMail::enrolled(),
            'newsletterReceipt' => $receipt,
            'showNewsletterConfirmation' => $this->confirmationRequested($receipt),
        ], headers: ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function newsletterReceipt(Request $request): JsonResponse
    {
        abort_if(RegistrationResponse::captureEnabled(), 404, headers: ['Cache-Control' => 'private, no-store']);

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

    /** Only trust a POST or flashed retry bound to this session and the original form choices. */
    private function signedAttemptId(Request $request, array $input, bool $priorMode = false): ?string
    {
        $id = $input['submission_attempt_id'] ?? null;
        $signature = $input['submission_attempt_signature'] ?? null;
        $shown = $input['giveaway_shown'] ?? null;
        $heroEntry = ($input['hero_entry'] ?? null) === '1';

        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($signature) || ! in_array($shown, [null, '0', '1'], true)) {
            return null;
        }
        foreach ($priorMode ? ['', ':receipt', ':hero-only', ':capture'] : [null] as $mode) {
            if (hash_equals($this->signAttempt($request, $id, $shown, $heroEntry, $mode), $signature)) {
                return $id;
            }
        }

        return null;
    }

    private function signAttempt(Request $request, string $attemptId, ?string $giveawayShown, bool $heroEntry, ?string $mode = null): string
    {
        // A form opened before Milestone 3 may still submit with the original signature.
        $message = $request->session()->token().':'.$attemptId;
        if ($giveawayShown !== null) {
            $message .= ':'.$giveawayShown;
        }

        // The dedicated quest entry is independent of the editable source and giveaway answers.
        if ($heroEntry) {
            $message .= ':hero';
        }

        // Provider health can change during a visit. Only the enrollment contract matters.
        $mode ??= match (true) {
            RegistrationMail::enrolled() => ':receipt',
            RegistrationResponse::workEnabled() => ':hero-only',
            RegistrationResponse::captureEnabled() => ':capture',
            default => '',
        };

        return hash_hmac('sha256', $message.$mode, config('app.key'));
    }
}
