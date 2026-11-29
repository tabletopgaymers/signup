<?php

namespace App\Actions;

use App\Jobs\SyncNewsletterContact;
use App\Models\Event;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Services\TurnstileVerification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubmitRegistration
{
    public function __construct(private TurnstileVerification $turnstile) {}

    /** Accept an unsaved, validated attempt while the registration route holds the session lock. */
    public function handle(string $attemptId, array $answers): Registration
    {
        $this->turnstile->verify($answers['cf-turnstile-response'] ?? null);

        return DB::transaction(function () use ($attemptId, $answers): Registration {
            $answer = isset($answers['giveaway_answer']) ? (bool) $answers['giveaway_answer'] : null;
            $event = null;
            if ($answer === true) {
                $event = Event::lockForUpdate()->find($answers['selected_event_id']);
            } else {
                // Give an omitted answer an acceptance time that is ordered with calendar edits and backfill.
                DB::table('event_calendar')->where('id', 1)->lockForUpdate()->sole();
            }

            $acceptedAt = now('UTC');
            if ($answer === true && ! $event?->acceptsEntriesAt($acceptedAt)) {
                throw ValidationException::withMessages([
                    'selected_event_id' => 'That giveaway is no longer available. Choose an open giveaway or select No to submit without entering.',
                ])->redirectTo(route('registrations.create'));
            }

            $referral = $answers['referral'] ?? null;
            $registration = Registration::create([
                ...Arr::only($answers, [
                    'first_name', 'last_name', 'email', 'source_key',
                    'source_other_detail', 'referral_other_detail', 'comments',
                ]),
                'submission_attempt_id' => $attemptId,
                'email_key' => Str::lower($answers['email']),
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

            if ($registration->newsletter && config('services.mailchimp.enabled') === true) {
                $sync = NewsletterSync::record($registration);
                SyncNewsletterContact::enqueueInTransaction($sync->id, $registration->getConnection());
            }

            return $registration;
        }, attempts: 3);
    }
}
