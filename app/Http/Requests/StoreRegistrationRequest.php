<?php

namespace App\Http\Requests;

use App\Models\Registration;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRegistrationRequest extends FormRequest
{
    protected $redirectRoute = 'registrations.create';

    public function rules(): array
    {
        $emailRules = [
            'bail', 'required', 'string', 'email:rfc',
            function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 254) {
                    $fail('The email address may not exceed 254 bytes.');
                }
            },
        ];

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => $emailRules,
            'email_confirmation' => $emailRules,
            'newsletter' => ['sometimes', 'boolean'],
            'referral' => ['nullable', 'string', Rule::in(['other'])],
            'referral_other_detail' => ['exclude_unless:referral,other', 'nullable', 'string', 'max:200'],
            'source_key' => ['nullable', 'string', Rule::in(array_keys(Registration::SOURCES))],
            'source_other_detail' => ['exclude_unless:source_key,other', 'nullable', 'string', 'max:200'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'cf-turnstile-response' => ['required', 'string', 'max:2048'],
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
            'cf-turnstile-response.required' => 'Complete the security check and try again.',
            'cf-turnstile-response.*' => 'Start a fresh security check and try again.',
        ];
    }
}
