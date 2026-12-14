<?php

namespace App\Http\Controllers;

use App\Actions\RegistrationLifecycle;
use App\Jobs\ResolveHeroRegistration;
use App\Jobs\SendRegistrationMessage;
use App\Models\Registration;
use App\Models\RegistrationMessage;
use App\Models\RegistrationMessageAttempt;
use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\RegistrationMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class HeroRecoveryController extends Controller
{
    public function index(): Response
    {
        $holds = RegistrationResponse::where('origin', app()->environment())
            ->where('hero_target', RegistrationResponse::heroTarget())->where('transport', RegistrationResponse::mailTransport())
            ->where('hero_state', 'held')->orderBy('id')->paginate(20);

        $messages = RegistrationMessage::whereIn('state', ['uncertain', 'held'])
            ->whereHas('response', fn ($query) => $query->where('origin', app()->environment())
                ->where('hero_target', RegistrationResponse::heroTarget())->where('transport', RegistrationResponse::mailTransport())->whereNull('settled_at'))
            ->with(['response:id,registration_id,transport', 'attempts'])->orderBy('id')->paginate(20, ['*'], 'messages');

        return response()->view('admin.hero-recovery', compact('holds', 'messages'))->header('Cache-Control', 'private, no-store');
    }

    /** Unsent messages have no delivery correlation. Never use this disposition for a transport attempt. */
    public function cancelUnsent(Request $request, int $id): RedirectResponse
    {
        $request->validate(['confirmed' => 'required|accepted']);
        $responseId = RegistrationMessage::findOrFail($id)->response_id;
        DB::transaction(function () use ($request, $id, $responseId) {
            $work = RegistrationResponse::lockForUpdate()->findOrFail($responseId);
            $registration = Registration::findOrFail($work->registration_id);
            $message = RegistrationMessage::where('response_id', $work->id)->lockForUpdate()->findOrFail($id);
            $invalidReceipt = $message->kind === 'receipt' && ! RegistrationMail::acceptsAddress($registration->email);
            abort_unless($invalidReceipt
                ? RegistrationMail::enabled() && app(HeroClient::class)->matchesTarget($work) && ! $work->settled_at
                : RegistrationMail::permits($work, $registration->email), 403);
            abort_unless(($invalidReceipt || ($message->kind === 'follow_up' && $message->link_held)) && $message->state === 'held'
                && $message->claim_until === null && $message->accepted_at === null
                && ! $message->attempts()->lockForUpdate()->first(), 409);

            $message->update(['state' => 'cancelled', 'cancelled_by' => $request->user()->id, 'cancelled_at' => now('UTC')]);
            RegistrationLifecycle::settle($work);
        }, attempts: 3);

        return redirect()->route('admin.hero-recovery.index')->with('status', 'Unsent registration email cancelled.');
    }

    /** Only a reviewed delivery correlation can resolve its own outstanding handoff. */
    public function resolve(Request $request, int $id): RedirectResponse
    {
        $input = $request->validate([
            'confirmed' => 'required|accepted', 'decision' => 'required|in:accepted,retry,cancel',
            'correlation' => 'required|string|max:100',
        ]);
        $attempt = RegistrationMessageAttempt::findOrFail($id);
        $responseId = $attempt->message->response_id;
        DB::transaction(function () use ($input, $attempt, $responseId, $request) {
            $work = RegistrationResponse::lockForUpdate()->findOrFail($responseId);
            $registration = Registration::findOrFail($work->registration_id);
            abort_unless(RegistrationMail::permits($work, $registration->email), 403);
            $message = RegistrationMessage::where('response_id', $work->id)->lockForUpdate()->findOrFail($attempt->message_id);
            $latest = $message->attempts()->latest('id')->lockForUpdate()->firstOrFail();
            $decision = $input['decision'];
            abort_unless($latest->is($attempt) && $latest->resolved_at === null && $message->claim_until === null
                && hash_equals($latest->correlation_id.'@tabletopgaymers.org', $input['correlation'])
                && (($message->state === 'uncertain' && $latest->outcome === 'uncertain')
                    || ($message->state === 'held' && $decision === 'cancel' && in_array($latest->outcome, ['held', 'temporary'], true))), 409);

            if ($decision === 'retry') {
                abort_if($message->attempts()->where('resolution', 'retry')->exists()
                    || ($work->hero_payload['email_address'] ?? null) !== $registration->email, 409);
                $message->state = 'waiting';
                $message->due_at = null;
            } elseif ($decision === 'accepted') {
                $message->state = 'accepted';
                $message->accepted_at = now('UTC');
            } else {
                $message->state = 'cancelled';
            }
            $latest->forceFill(['resolved_by' => $request->user()->id, 'resolved_at' => now('UTC'), 'resolution' => $decision])->save();
            $message->save();
            RegistrationLifecycle::settle($work);
            if ($decision === 'retry' || ($decision === 'accepted' && $message->fallback && ! $work->settled_at)) {
                SendRegistrationMessage::wake($work->id);
            }
        }, attempts: 3);

        return redirect()->route('admin.hero-recovery.index')->with('status', 'Delivery decision recorded.');
    }

    public function retry(Request $request, int $id): RedirectResponse
    {
        $request->validate(['reconciled' => 'required|accepted']);
        $queued = (new ResolveHeroRegistration($id))->retry($request->user()->id);

        return redirect()->route('admin.hero-recovery.index')->with('status', $queued
            ? 'One Hero retry queued. No confirmation will be resent.'
            : 'Retry unavailable. Check the hold, earlier requests and current settings.');
    }
}
