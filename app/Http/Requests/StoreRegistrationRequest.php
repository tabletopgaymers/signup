<?php

namespace App\Http\Requests;

use App\Models\Event;
use App\Models\Registration;
use App\Services\RegistrationMail;
use App\Services\TurnstileVerification;
use App\Support\StageRehearsal;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRegistrationRequest extends FormRequest
{
    protected $redirectRoute = 'registrations.create';

    protected function prepareForValidation(): void
    {
        if ($this->input('source_key') === 'talked-with-volunteer') {
            $this->merge(['source_key' => Registration::currentSourceKey($this->input('source_key'))]);
        }

        // The radio carries either a convention ID or zero. Still accept the old two-field form.
        if ($this->has('giveaway_choice')) {
            $choice = $this->input('giveaway_choice');
            $this->merge([
                'giveaway_answer' => $choice === '0' || $choice === 0 ? '0' : '1',
                'selected_event_id' => is_string($choice) || is_int($choice) ? $choice : null,
            ]);
        }
    }

    public function rules(TurnstileVerification $turnstile): array
    {
        $stageBrowser = StageRehearsal::skipsBrowserTurnstile($this->user(), $this->input('email'), $this->input('comments'));
        $emailRules = [
            'bail', 'required', 'string', 'email:rfc',
            function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 254) {
                    $fail('The email address may not exceed 254 bytes.');
                } elseif (RegistrationMail::enrolled() && ! RegistrationMail::acceptsAddress($value)) {
                    $fail('Enter an email address that can receive the registration confirmation.');
                }
            },
        ];

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => $emailRules,
            'email_confirmation' => $emailRules,
            'newsletter' => ['sometimes', 'boolean'],
            'referral' => ['bail', 'nullable', 'string', function (string $attribute, string $value, Closure $fail): void {
                if ($value !== 'other' && (! ctype_digit($value) || ! Event::whereKey($value)->exists())) {
                    $fail('Choose a convention from the list or select Other.');
                }
            }],
            'referral_other_detail' => ['exclude_unless:referral,other', 'nullable', 'string', 'max:200'],
            'source_key' => ['nullable', 'string', Rule::in(array_keys(Registration::SOURCES))],
            'source_other_detail' => ['exclude_unless:source_key,other', 'nullable', 'string', 'max:200'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'giveaway_answer' => ['exclude_unless:giveaway_shown,1', 'required', 'boolean'],
            'selected_event_id' => ['exclude_unless:giveaway_shown,1', 'exclude_unless:giveaway_answer,1', 'required', 'integer', 'min:1'],
            'cf-turnstile-response' => $turnstile->isTestMode() || $stageBrowser ? ['exclude'] : ['required', 'string', 'max:2048'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['email', 'email_confirmation'])) {
                    return;
                }

                if (Str::lower($this->input('email')) !== Str::lower($this->input('email_confirmation'))) {
                    $validator->errors()->add('email_confirmation', 'The email addresses must match.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'giveaway_answer.required' => 'Choose whether to enter the giveaway.',
            'selected_event_id.required' => 'Choose an open giveaway.',
            'cf-turnstile-response.required' => 'Complete the security check and try again.',
            'cf-turnstile-response.*' => 'Start a fresh security check and try again.',
        ];
    }
}
