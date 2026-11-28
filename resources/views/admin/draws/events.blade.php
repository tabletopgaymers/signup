<x-staff-layout title="Giveaway draws">
    <x-tg-ui::app.page-heading title="Giveaway draws" />
    @if ($events->isEmpty())
        <x-tg-ui::app.panel><p>No events have been configured.</p></x-tg-ui::app.panel>
    @else
        <x-tg-ui::app.table-region label="Events with giveaways">
            <table>
                <thead><tr><th scope="col">Event</th><th scope="col">Local dates</th><th scope="col">Draw status</th></tr></thead>
                <tbody>
                    @foreach ($events as $event)
                        <tr>
                            <td><a href="{{ route('admin.draws.index', $event) }}">{{ $event->name }}</a></td>
                            <td>{{ $event->start_date }} to {{ $event->stop_date }}</td>
                            <td>{{ ! $event->giveaway_enabled ? 'Disabled' : ($event->final_draw_id ? 'Final draw completed' : 'Regular or final draw') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-tg-ui::app.table-region>
    @endif
    <x-staff-pagination :paginator="$events" />
</x-staff-layout>
