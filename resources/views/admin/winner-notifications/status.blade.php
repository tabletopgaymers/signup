<x-staff-layout title="Draw results">
    <x-tg-ui::app.page-heading title="Draw results" :description="$draw->event_name">
        <x-slot:actions>
            <x-tg-ui::app.action :href="route('admin.draws.index', $event)">Draw history</x-tg-ui::app.action>
        </x-slot:actions>
    </x-tg-ui::app.page-heading>

    <x-tg-ui::app.panel heading="Winner notifications">
        <p>{{ ucfirst($draw->kind) }} draw · {{ $draw->drawn_at->format('Y-m-d H:i:s') }} UTC</p>
        @if ($draw->outcome !== 'completed')
            <p>Only {{ $draw->available_count }} eligible. No winners selected.</p>
        @elseif ($draw->dispatch_deadline_at === null)
            <p>This rehearsal draw predates winner notifications. Results are hidden.</p>
        @elseif (! $draw->resultsAvailable())
            <p>Signup is trying to queue the messages. Reload to check for results.</p>
        @else
            <div class="app-actions">
                <x-tg-ui::app.action :href="route('admin.draws.print', [$event, $draw])">Print pickup sheet</x-tg-ui::app.action>
                <x-tg-ui::app.action :href="route('admin.draws.export', [$event, $draw])">Download CSV</x-tg-ui::app.action>
            </div>
            <x-tg-ui::app.table-region label="Winners and notification status">
                <table>
                    <thead><tr><th scope="col">Last name</th><th scope="col">First name</th><th scope="col">Email</th><th scope="col">Notifications</th>@if ($canSend)<th scope="col">Actions</th>@endif</tr></thead>
                    <tbody>
                    @foreach ($winners as $winner)
                        <tr>
                            <td>{{ $winner->last_name }}</td>
                            <td>{{ $winner->first_name }}</td>
                            <td>{{ $winner->email }}</td>
                            <td>
                                <ul>
                                @foreach ($winner->notifications as $notification)
                                    <li>
                                        {{ $notification->kind === 'initial' ? 'Initial message' : 'Follow-up' }} · {{ $notification->statusLabel() }}
                                        @if ($notification->queue_outcome === 'failed')
                                            <div>Could not queue on the first pass</div>
                                        @elseif ($notification->kind === 'initial' && $notification->queue_outcome === null)
                                            <div>First queue outcome unconfirmed</div>
                                        @endif
                                    </li>
                                @endforeach
                                </ul>
                            </td>
                            @if ($canSend)
                                <td><a href="{{ route('admin.draws.follow-up.edit', [$event, $draw, $winner]) }}">Send follow-up</a></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </x-tg-ui::app.table-region>
            <x-staff-pagination :paginator="$winners" />
        @endif
    </x-tg-ui::app.panel>
</x-staff-layout>
