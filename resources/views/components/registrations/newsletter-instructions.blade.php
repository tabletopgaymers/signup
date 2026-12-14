{{-- RegistrationConfirmation passes an instruction only for an opt-in. Use retrying only for scheduled work. --}}
@props(['outcome'])

<h2>Tabletop Gaymers Newsletter</h2>
<p>
    @switch($outcome)
        @case('confirmation_requested')
            Look for a confirmation email from Mailchimp. Follow the link in that email to finish signing up for the Tabletop Gaymers newsletter.
            @break
        @case('pending')
            Look for your original Mailchimp confirmation email and follow its link. If you can’t find it, you can try again using the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a>.
            @break
        @case('subscribed')
            You’re already subscribed to the Tabletop Gaymers newsletter. Thanks for being on the list!
            @break
        @case('unsubscribed')
            To rejoin the Tabletop Gaymers newsletter, use the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a> and follow the confirmation instructions.
            @break
        @case('cleaned')
            Please check that your email address is correct. Use the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a> to try again with a working address.
            @break
        @case('archived')
            To complete your newsletter signup, use the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a> and follow the instructions there.
            @break
        @case('retrying')
            We couldn’t complete your newsletter signup right now. We’ll try again. If you’d rather finish it yourself, use the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a>.
            @break
        @default
            You can sign up yourself using the <a href="https://eepurl.com/bmk2xn">TG Newsletter signup form</a>.
    @endswitch
</p>
