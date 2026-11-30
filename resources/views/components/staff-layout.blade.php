{{-- Shared TG UI shell for sign-in and administration. Authenticated officers get navigation from their current policy grants. --}}
@props(['title'])
@php
    $officer = auth('web')->user();
    $navigation = [];
    if ($officer?->isOfficer()) {
        $navigation = [
            ['label' => 'Administration', 'href' => route('admin.home'), 'current' => request()->routeIs('admin.home')],
            ['label' => 'Registrations', 'href' => route('admin.registrations.index'), 'current' => request()->routeIs('admin.registrations.*')],
            ['label' => 'Giveaway draws', 'href' => route('admin.draws.events'), 'current' => request()->routeIs('admin.draws.*')],
        ];
        if ($officer->can('manage', \App\Models\Event::class)) {
            $navigation[] = ['label' => 'Winner message', 'href' => route('admin.winner-message.edit'), 'current' => request()->routeIs('admin.winner-message.*')];
            $navigation[] = ['label' => 'Events', 'href' => route('admin.events.index'), 'current' => request()->routeIs('admin.events.*')];
        }
        if ($officer->can('manageConventionManagers', \App\Models\User::class)) {
            $navigation[] = ['label' => 'Convention Managers', 'href' => route('admin.convention-managers.index'), 'current' => request()->routeIs('admin.convention-managers.*')];
        }
    }
@endphp
<x-tg-ui::app.shell :$title app-name="TG Signup" :$navigation>
    @if ($officer)
        <x-slot:header-actions>
            @if ($testName = session(\App\Http\Middleware\MicrosoftTestSession::DISPLAY_NAME))
                <span>{{ $testName }}</span>
            @endif
            <form method="post" action="{{ route('logout') }}">
                @csrf
                <x-tg-ui::app.action type="submit" size="small">Sign out</x-tg-ui::app.action>
            </form>
        </x-slot:header-actions>
    @endif
    {{ $slot }}
</x-tg-ui::app.shell>
