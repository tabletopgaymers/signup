<x-layout title="Thank you · Tabletop Gaymers">
    <x-registrations.page-heading subtitle="Thank you for registering!" />
    <p>We appreciate you being part of the Tabletop Gaymers community.</p>
    @if ($emailEnabled)
        <p>Check your email for your registration confirmation.</p>
    @elseif ($newsletterReceipt !== null)
        <x-registrations.newsletter-notice :receipt="$newsletterReceipt" :confirmed="$showNewsletterConfirmation" />
    @endif
    <p class="return-link"><a href="https://tabletopgaymers.org">Visit the Tabletop Gaymers website</a></p>
</x-layout>
