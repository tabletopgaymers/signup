{{-- Shared TG UI shell for sign-in and administration. Authenticated officers get navigation from their current policy grants. --}}
@props(['title', 'preparationId' => null])
@php
    $officer = auth('web')->user();
    $navigation = [];
    if ($officer?->isOfficer()) {
        $navigation = [
            ['label' => 'Administration', 'href' => route('admin.home'), 'current' => request()->routeIs('admin.home')],
            ['label' => 'Registrations', 'href' => route('admin.registrations.index'), 'current' => request()->routeIs('admin.registrations.*')],
            ['label' => 'Giveaway draws', 'href' => route('admin.draws.events'), 'current' => request()->routeIs('admin.draws.*')],
        ];
        if ($officer->can('prune', \App\Models\Registration::class)) {
            $navigation[] = ['label' => 'Record retention', 'href' => route('admin.retention.select'), 'current' => request()->routeIs('admin.retention.*')];
        }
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
    @if ($navigation)
        <x-slot:navigationBrand>
            <div class="app-brand"><a href="{{ route('admin.home') }}">TG Signup</a></div>
        </x-slot:navigationBrand>
    @endif
    <x-slot:head>
        @vite('resources/js/staff-shell.js')
    </x-slot:head>
    @php
        // The controller supplies the marker for /login; the other guest route must omit it.
        $preparationId = request()->is('admin', 'admin/*')
            ? \App\Support\ReleaseMetadata::preparationId()
            : $preparationId;
    @endphp
    <x-slot:footer>
        <x-staff-release-footer :$preparationId />
    </x-slot:footer>
    @if ($officer)
        <x-slot:header-actions>
            <details class="app-account" id="app-account">
                <summary class="app-account-trigger">
                    <span class="app-account-name">{{ session(\App\Http\Middleware\MicrosoftTestSession::DISPLAY_NAME) ?? $officer->name }}</span>
                    <span aria-hidden="true">▾</span>
                </summary>
                <div class="app-account-panel">
                    <form method="post" action="{{ route('logout') }}">
                        @csrf
                        <x-tg-ui::app.action variant="danger" type="submit">Sign out</x-tg-ui::app.action>
                    </form>
                </div>
            </details>
        </x-slot:header-actions>
    @endif
    {{ $slot }}
</x-tg-ui::app.shell>
