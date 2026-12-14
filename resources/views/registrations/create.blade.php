<x-layout title="Register Your Ribbon · Tabletop Gaymers">
    @if (! $turnstileTestMode && $turnstileReady)
        @push('head')
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        @endpush
    @endif

    <x-registrations.page-heading subtitle="Register Your Ribbon" />
    <p>Thank you for showing your pride and support by wearing a GAYMER or ALLY ribbon! Please register your ribbon by completing this form so that we can keep in touch.@if ($emailEnabled) We'll send you an email confirming your registration.@endif</p>
    @if ($emailEnabled)
        <p>Registering your ribbon also earns you bonus XP in the <a href="https://hero.tabletopgaymers.org/">Tabletop Gaymers Hero program</a>. If you're not already a Hero, we'll email you an invitation to join. Participation is entirely optional.</p>
    @endif

    @if ($errors->any())
        <div class="form-feedback" role="alert">
            <p>Please review the following fields.</p>
            <ul>
                @foreach ($errors->getMessages() as $field => $messages)
                    <li><a href="#{{ $field }}">{{ $messages[0] }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif

    <form class="registration-form" action="{{ route('registrations.store') }}" method="post">
        @csrf
        <input type="hidden" name="submission_attempt_id" value="{{ $attemptId }}">
        <input type="hidden" name="submission_attempt_signature" value="{{ $attemptSignature }}">
        <input type="hidden" name="giveaway_shown" value="{{ $giveawayShown }}">

        @if ($heroEntry)
            <input type="hidden" name="hero_entry" value="1">
        @endif

        <div class="name-fields">
            <x-registrations.text-field name="first_name" label="First name" autocomplete="given-name" :maxlength="100" required />
            <x-registrations.text-field name="last_name" label="Last name" autocomplete="family-name" :maxlength="100" required />
        </div>
        <x-registrations.text-field name="email" label="Email" type="email" autocomplete="email" :maxlength="254" required />
        <x-registrations.text-field name="email_confirmation" label="Confirm email" type="email" autocomplete="off" :maxlength="254" required />

        <fieldset class="registration-choice-section">
            <legend>Tabletop Gaymers Newsletter</legend>
            <p id="newsletter-description">Our newsletter is sent out a few times a month and helps keep the community up to date on our events and activities. If you are already subscribed, your existing subscription stays as it is.</p>
            <label class="checkbox-field">
                <input id="newsletter" name="newsletter" type="checkbox" value="1" @checked($newsletter)
                       aria-describedby="newsletter-description @error('newsletter') newsletter-error @enderror"
                       @error('newsletter') aria-invalid="true" @enderror>
                <span>Subscribe to the Tabletop Gaymers newsletter</span>
            </label>
            @error('newsletter') <p class="field-error" id="newsletter-error">{{ $message }}</p> @enderror
        </fieldset>

        @if ($giveawayShown === '1')
            <x-registrations.giveaway :events="$openGiveaways" :choice="$giveawayChoice" />
        @endif

        <fieldset>
            <legend>Optional Questions</legend>

            <div class="form-field">
                <label for="referral">Where did you hear about us?</label>
                <select id="referral" name="referral"
                        @error('referral') aria-invalid="true" aria-describedby="referral-error" @enderror>
                    <option value="">Select an answer</option>
                    @foreach ($events as $event)
                        <option value="{{ $event->id }}" @selected((string) $event->id === $referral)>{{ $event->name }}</option>
                    @endforeach
                    <option value="other" @selected($referral === 'other')>Other</option>
                </select>
                @error('referral') <p class="field-error" id="referral-error">{{ $message }}</p> @enderror
                <x-registrations.text-field name="referral_other_detail" label="If you selected Other, where did you hear about us?" :maxlength="200" />
            </div>

            <div class="form-field">
                <label for="source_key">What led you here?</label>
                <select id="source_key" name="source_key"
                        @error('source_key') aria-invalid="true" aria-describedby="source_key-error" @enderror>
                    <option value="">Select an answer</option>
                    @foreach ($sources as $key => $label)
                        <option value="{{ $key }}" @selected($key === $selectedSource)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('source_key') <p class="field-error" id="source_key-error">{{ $message }}</p> @enderror
                <x-registrations.text-field name="source_other_detail" label="If you selected Other, what led you here?" :maxlength="200" />
            </div>

            <div class="form-field">
                <label for="comments">Comments</label>
                <textarea id="comments" name="comments" rows="3" maxlength="2000"
                          @error('comments') aria-invalid="true" aria-describedby="comments-error" @enderror>{{ is_string(old('comments')) ? old('comments') : '' }}</textarea>
                @error('comments') <p class="field-error" id="comments-error">{{ $message }}</p> @enderror
            </div>
        </fieldset>

        @unless ($turnstileTestMode)
            <div id="cf-turnstile-response" tabindex="-1">
                @if ($turnstileReady)
                    <div class="cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}" data-action="{{ \App\Services\TurnstileVerification::REGISTRATION_ACTION }}" data-size="flexible" data-appearance="interaction-only"></div>
                    <noscript><p>Enable JavaScript to complete the security check.</p></noscript>
                @else
                    <p class="field-error">The security check is temporarily unavailable. Please try again later.</p>
                @endif
                @error('cf-turnstile-response') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        @endunless
        <button type="submit" @disabled(! $turnstileTestMode && ! $turnstileReady)>Register my ribbon</button>
    </form>
</x-layout>
