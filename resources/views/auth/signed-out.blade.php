<x-staff-layout title="Signed out">
    <x-tg-ui::app.page-heading title="You’re signed out" />
    <x-tg-ui::app.panel>
        <x-tg-ui::app.action :href="route('login')">Return to staff sign-in</x-tg-ui::app.action>
    </x-tg-ui::app.panel>
</x-staff-layout>
