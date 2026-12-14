<x-staff-layout title="Administration">
    <x-tg-ui::app.page-heading title="Administration" />
    <x-tg-ui::app.panel-stack>
        <x-tg-ui::app.panel heading="Registrations">
            <p>Review ribbon registrations and download a CSV.</p>
            <x-tg-ui::app.action :href="route('admin.registrations.index')">Browse registrations</x-tg-ui::app.action>
        </x-tg-ui::app.panel>
        @can('recoverHero', \App\Models\Registration::class)
            <x-tg-ui::app.panel heading="Hero recovery">
                <x-tg-ui::app.action :href="route('admin.hero-recovery.index')">Review held requests</x-tg-ui::app.action>
            </x-tg-ui::app.panel>
        @endcan
        <x-tg-ui::app.panel heading="Giveaway draws">
            <x-tg-ui::app.action :href="route('admin.draws.events')">Choose an event</x-tg-ui::app.action>
        </x-tg-ui::app.panel>
        @can('manage', \App\Models\Event::class)
            <x-tg-ui::app.panel heading="Events">
                <p>Manage convention dates and giveaways.</p>
                <x-tg-ui::app.action :href="route('admin.events.index')">Manage events</x-tg-ui::app.action>
            </x-tg-ui::app.panel>
        @endcan
        @can('manageConventionManagers', \App\Models\User::class)
            <x-tg-ui::app.panel heading="Convention Managers">
                <p>Grant or revoke manager access for other officers.</p>
                <x-tg-ui::app.action :href="route('admin.convention-managers.index')">Manage access</x-tg-ui::app.action>
            </x-tg-ui::app.panel>
        @endcan
    </x-tg-ui::app.panel-stack>
</x-staff-layout>
