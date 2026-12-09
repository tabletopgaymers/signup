<x-staff-layout title="Staff sign-in" :$preparationId>
    <x-tg-ui::app.page-heading title="Staff sign-in" />
    <x-tg-ui::app.panel>
        <p>Sign in with your Tabletop Gaymers Microsoft account.</p>
        @error('microsoft')
            <p role="alert">{{ $message }}</p>
        @enderror
        @if ($ready)
            <x-tg-ui::app.action variant="primary" :href="route('microsoft.redirect')">Sign in with Microsoft</x-tg-ui::app.action>
        @else
            <p>Microsoft sign-in is currently unavailable.</p>
        @endif
    </x-tg-ui::app.panel>
</x-staff-layout>
