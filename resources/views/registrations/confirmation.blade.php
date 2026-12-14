<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $followUp ? \App\Support\RegistrationConfirmation::FOLLOW_UP_SUBJECT : \App\Support\RegistrationConfirmation::SUBJECT }}</title>
</head>
<body>
    <p>Hello {{ $firstName }}!</p>
    @unless ($followUp)
        <p>Thank you for registering your ribbon! Your registration is confirmed.</p>
        @if ($giveaway !== null)
            <p>You have been entered into our "{{ $giveaway }}" Giveaway. If you are randomly selected, you will receive an email about how to collect your prize.</p>
        @endif
        @if ($newsletter !== null)
            <x-registrations.newsletter-instructions :outcome="$newsletter" />
        @endif
    @endunless
    <x-registrations.hero-credit :origin="$heroOrigin" :status="$heroStatus" :$xp :$eventName :$link />
    <p>– Tabletop Gaymers</p>
    <footer><a href="https://tabletopgaymers.org/">Tabletop Gaymers</a></footer>
</body>
</html>
