<x-layout title="Thank you · Tabletop Gaymers">
    <p class="organization">Tabletop Gaymers</p>
    <h1>Thank you for registering!</h1>
    <p>Thanks for being part of the Tabletop Gaymers community.</p>
    @if ($newsletterReceipt !== null)
        <x-registrations.newsletter-notice :receipt="$newsletterReceipt" :confirmed="$showNewsletterConfirmation" />
    @endif
    <p class="return-link"><a href="{{ route('registrations.create') }}">Back to Register Your Ribbon</a></p>
</x-layout>
