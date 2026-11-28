<x-staff-layout title="Microsoft test sign-in">
    <x-tg-ui::app.page-heading title="Microsoft test sign-in" />
    <x-tg-ui::app.panel>
        <form method="post" action="{{ route('microsoft-test.store') }}">
            @csrf
            <x-tg-ui::app.field name="email" for="email" label="Tabletop Gaymers email">
                <input id="email" name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" maxlength="254" autocomplete="email" required>
            </x-tg-ui::app.field>
            <x-tg-ui::app.action type="submit" variant="primary">Sign-In</x-tg-ui::app.action>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
