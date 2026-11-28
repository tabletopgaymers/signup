<x-staff-layout title="Confirm giveaway draw">
    <x-tg-ui::app.page-heading title="Confirm giveaway draw" />
    <x-tg-ui::app.panel :heading="$event->name">
        <p>{{ ucfirst($kind) }} draw for {{ $count }} {{ $count === 1 ? 'winner' : 'winners' }}.</p>
        @if ($kind === 'final')
            <p>If this draw succeeds, it closes public entry for this event and freezes the pool for supplemental draws. Ribbon registration stays open.</p>
        @elseif ($kind === 'supplemental')
            <p>This draw uses the pool frozen by the final draw and excludes earlier winners.</p>
        @endif
        <form method="post" action="{{ route('admin.draws.store', $event) }}">
            @csrf
            <input type="hidden" name="request_id" value="{{ $requestId }}">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <input type="hidden" name="count" value="{{ $count }}">
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            <div class="app-actions">
                <x-tg-ui::app.action variant="primary" type="submit">Confirm draw</x-tg-ui::app.action>
                <x-tg-ui::app.action :href="route('admin.draws.index', $event)">Cancel</x-tg-ui::app.action>
            </div>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
