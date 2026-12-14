<?php

namespace App\Actions;

use App\Jobs\SyncNewsletterContact;
use App\Models\Event;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Models\RegistrationResponse;
use App\Models\User;
use App\Services\TurnstileVerification;
use App\Support\StageRehearsal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubmitRegistration
{
    public function __construct(private TurnstileVerification $turnstile) {}

    /** Accept an unsaved, validated attempt while the registration route holds the session lock. */
    public function handle(string $attemptId, array $answers, ?User $officer = null, bool $heroEntry = false): Registration
    {
        $email = $answers['email'];
        $emailKey = Str::lower($email);
        if (app()->environment('local', 'testing') && RegistrationResponse::captureEnabled()
            && ! str_ends_with($emailKey, '.test')) {
            throw ValidationException::withMessages(['email' => 'Use a synthetic .test email address for this rehearsal.']);
        }
        $comments = $answers['comments'] ?? null;
        $browserCase = StageRehearsal::reservedBrowserCase($emailKey);
        if ($browserCase !== null && ! StageRehearsal::ownsBrowserCase($officer, $browserCase, $comments)) {
            throw ValidationException::withMessages(['email' => 'This address is reserved for the active Stage rehearsal.']);
        }
        if (! StageRehearsal::skipsBrowserTurnstile($officer, $email, $comments)) {
            $this->turnstile->verify($answers['cf-turnstile-response'] ?? null);
        }

        return DB::transaction(function () use ($attemptId, $answers, $browserCase, $emailKey, $heroEntry): Registration {
            $answer = isset($answers['giveaway_answer']) ? (bool) $answers['giveaway_answer'] : null;
            $event = null;
            // Order overlapping Hero submissions before assigning the acceptance instant, including direct entries.
            if ($browserCase !== null || $answer !== true || RegistrationResponse::workEnabled()) {
                // The calendar lock orders omitted answers with backfill and serializes reserved addresses across verification paths.
                DB::table('event_calendar')->where('id', 1)->lockForUpdate()->sole();
            }
            if ($answer === true) {
                $event = Event::lockForUpdate()->find($answers['selected_event_id']);
            }
            if ($browserCase !== null) {
                $this->checkStageBrowserCase($browserCase, $emailKey, $answer, $event);
            }

            $acceptedAt = now('UTC');
            if ($answer === true && ! $event?->acceptsEntriesAt($acceptedAt)) {
                throw ValidationException::withMessages([
                    'selected_event_id' => 'That giveaway is no longer available. Choose an open giveaway or continue without entering.',
                ])->redirectTo(route('registrations.create'));
            }

            $referral = $answers['referral'] ?? null;
            $registration = Registration::create([
                ...Arr::only($answers, [
                    'first_name', 'last_name', 'email', 'source_key',
                    'source_other_detail', 'referral_other_detail', 'comments',
                ]),
                'submission_attempt_id' => $attemptId,
                'email_key' => $emailKey,
                'newsletter' => (bool) ($answers['newsletter'] ?? false),
                'referral_other' => $referral === 'other' ? true : null,
                'referral_event_id' => $referral !== 'other' ? $referral : null,
                'selected_event_id' => $event?->id,
                'giveaway_answer' => $answer,
                'accepted_at' => $acceptedAt,
            ]);

            if ($event !== null) {
                $registration->giveawayEntries()->create([
                    'event_id' => $event->id,
                    'entered_at' => $acceptedAt,
                    'retroactive' => false,
                ]);
            }

            RegistrationResponse::capture($registration, $event, $heroEntry);

            if ($browserCase === null && $registration->newsletter && config('services.mailchimp.enabled') === true) {
                $sync = NewsletterSync::record($registration);
                SyncNewsletterContact::enqueueInTransaction($sync->id, $registration->getConnection());
            }

            return $registration;
        }, attempts: 3);
    }

    /** Check the rehearsal target and one-use case while the calendar and any chosen event are locked. */
    private function checkStageBrowserCase(int $case, string $emailKey, ?bool $answer, ?Event $event): void
    {
        if (! app(StageRehearsal::class)->connectedStageWriter(DB::connection())) {
            throw ValidationException::withMessages(['cf-turnstile-response' => 'The security check is temporarily unavailable. Please try again.']);
        }

        $choiceMatches = match (true) {
            $case <= 12 => $event?->slug === StageRehearsal::slug('overlap'),
            $case <= 24 => $event?->slug === StageRehearsal::slug('browser'),
            default => $answer === false,
        };
        if (! $choiceMatches) {
            throw ValidationException::withMessages(['giveaway_answer' => 'Choose the giveaway option assigned to this rehearsal case.']);
        }

        if (Registration::where('email_key', $emailKey)->lockForUpdate()->first(['id']) !== null) {
            throw ValidationException::withMessages(['email' => 'This rehearsal address has already registered.']);
        }
    }
}
