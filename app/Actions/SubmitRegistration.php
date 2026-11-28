<?php

namespace App\Actions;

use App\Models\Registration;
use App\Services\TurnstileVerification;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class SubmitRegistration
{
    public function __construct(private TurnstileVerification $turnstile) {}

    /** Accept an unsaved, validated attempt while the registration route holds the session lock. */
    public function handle(string $attemptId, array $answers): void
    {
        $this->turnstile->verify($answers['cf-turnstile-response']);

        Registration::create([
            ...Arr::only($answers, [
                'first_name', 'last_name', 'email', 'source_key',
                'source_other_detail', 'referral_other_detail', 'comments',
            ]),
            'submission_attempt_id' => $attemptId,
            'email_key' => Str::lower($answers['email']),
            'newsletter' => (bool) ($answers['newsletter'] ?? false),
            'referral_other' => ($answers['referral'] ?? null) === 'other' ? true : null,
            'accepted_at' => now('UTC'),
        ]);
    }
}
