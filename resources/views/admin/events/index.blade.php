<x-staff-layout title="Events">
    <x-tg-ui::app.page-heading title="Events">
        <x-slot:actions>
            <x-tg-ui::app.action variant="primary" :href="route('admin.events.create')">Create event</x-tg-ui::app.action>
        </x-slot:actions>
    </x-tg-ui::app.page-heading>

    @if ($events->isEmpty())
        <x-tg-ui::app.panel><p>No events have been configured.</p></x-tg-ui::app.panel>
    @else
        <x-tg-ui::app.table-region label="Convention events">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Event</th>
                        <th scope="col">Local dates</th>
                        <th scope="col">Time zone</th>
                        <th scope="col">Giveaway</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($events as $event)
                        <tr>
                            <td><a href="{{ route('admin.events.edit', $event) }}">{{ $event->name }}</a></td>
                            <td>{{ $event->start_date }} to {{ $event->stop_date }}</td>
                            <td>{{ $event->timezone }}</td>
                            <td>{{ $event->giveaway_enabled ? 'Enabled' : 'Disabled' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-tg-ui::app.table-region>
    @endif

    <x-staff-pagination :paginator="$events" />
</x-staff-layout>
