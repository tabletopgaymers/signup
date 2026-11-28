<x-staff-layout title="Administration">
    <x-tg-ui::app.page-heading title="Administration" />
    <x-tg-ui::app.panel-stack>
        <x-tg-ui::app.panel heading="Registrations">
            <p>Review ribbon registrations and download a CSV.</p>
            <x-tg-ui::app.action :href="route('admin.registrations.index')">Browse registrations</x-tg-ui::app.action>
        </x-tg-ui::app.panel>
        @can('manageConventionManagers', \App\Models\User::class)
            <x-tg-ui::app.panel heading="Convention Managers">
                <p>Grant or revoke manager access for other officers.</p>
                <x-tg-ui::app.action :href="route('admin.convention-managers.index')">Manage access</x-tg-ui::app.action>
            </x-tg-ui::app.panel>
        @endcan
    </x-tg-ui::app.panel-stack>
</x-staff-layout>
