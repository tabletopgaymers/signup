{{-- Render the exact submission's notice. Briefly check only Signup's same-session display result. --}}
@props(['receipt', 'confirmed'])

<div aria-live="polite">
    <p id="newsletter-confirmation" @if (! $confirmed) hidden @endif>Check your inbox for a Mailchimp email to confirm your newsletter subscription.</p>
</div>
@unless ($confirmed)
    <script>
        (() => {
            const statusUrl = {{ Js::from(route('registrations.newsletter-receipt', ['receipt' => $receipt])) }};
            const deadline = performance.now() + 8000;
            const check = async () => {
                const remaining = deadline - performance.now();
                if (remaining <= 0 || document.visibilityState === 'hidden') {
                    return;
                }
                try {
                    const response = await fetch(statusUrl, {
                        headers: { Accept: 'application/json' },
                        signal: AbortSignal.timeout(Math.min(remaining, 1500) | 0),
                    });
                    if (response.ok && (await response.json()).confirmation_requested === true) {
                        document.getElementById('newsletter-confirmation').hidden = false;
                        return;
                    }
                } catch {
                    // The receipt stays usable when a check fails or times out.
                }
                window.setTimeout(check, 1000);
            };
            window.setTimeout(check, 750);
        })();
    </script>
@endunless
