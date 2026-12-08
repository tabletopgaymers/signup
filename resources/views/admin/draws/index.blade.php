<x-staff-layout :title="$event->name.' draws'">
    <x-tg-ui::app.page-heading :title="$event->name.' draws'">
        <x-slot:actions>
            <x-tg-ui::app.action :href="route('admin.draws.events')">Choose another event</x-tg-ui::app.action>
            @can('retire', $event)
                <x-tg-ui::app.action :href="route('admin.retirement.select', $event)">Review retirement</x-tg-ui::app.action>
            @endcan
        </x-slot:actions>
    </x-tg-ui::app.page-heading>

    @if ($event->retired_at !== null)
        <p>This giveaway is retired.</p>
    @elseif (! $event->giveaway_enabled)
        <p>This giveaway is disabled.</p>
    @endif
    @if ($event->final_draw_id)
        <p>A final draw closed public giveaway entry for this event.</p>
    @endif

    @if ($kinds !== [])
        <x-tg-ui::app.panel heading="Set up a draw">
            <p>Use synthetic entries for this rehearsal.</p>
            <form method="post" action="{{ route('admin.draws.confirm', $event) }}">
                @csrf
                <x-tg-ui::app.field name="kind" for="kind" label="Draw type">
                    <select name="kind" id="kind">
                        @foreach ($kinds as $kind)
                            <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ ucfirst($kind) }}</option>
                        @endforeach
                    </select>
                </x-tg-ui::app.field>
                <x-tg-ui::app.field name="count" for="count" label="Number of winners">
                    <input id="count" name="count" type="number" min="1" max="4294967295" step="1" required value="{{ is_scalar(old('count', 1)) ? old('count', 1) : '' }}">
                </x-tg-ui::app.field>
                <x-tg-ui::app.action variant="primary" type="submit">Review draw</x-tg-ui::app.action>
            </form>
        </x-tg-ui::app.panel>
    @else
        @error('kind')
            <p role="alert">{{ $message }}</p>
        @enderror
    @endif

    <x-tg-ui::app.panel heading="Draw history">
        @if ($draws->isEmpty())
            <p>No draws have been recorded.</p>
        @else
            @if ($result)
                <p role="status">
                    @if ($result->outcome === 'completed')
                        Draw completed. {{ $result->requested_count }} selected from {{ $result->available_count }} eligible.
                    @else
                        Only {{ $result->available_count }} eligible. No winners selected.
                        @if ($result->available_count && in_array($result->kind, $kinds, true))
                            Review and confirm a smaller count to try again.
                        @endif
                    @endif
                </p>
            @endif
            <x-tg-ui::app.table-region label="Draw outcomes">
                <table>
                    <thead>
                        <tr><th scope="col">Draw time (UTC)</th><th scope="col">Type</th><th scope="col">Requested</th><th scope="col">Eligible</th><th scope="col">Selected</th><th scope="col">Outcome</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($draws as $draw)
                            <tr>
                                <td>{{ $draw->drawn_at->format('Y-m-d H:i:s') }}</td>
                                <td>{{ ucfirst($draw->kind) }}</td>
                                <td>{{ $draw->requested_count }}</td>
                                <td>{{ $draw->available_count }}</td>
                                <td>{{ $draw->outcome === 'completed' ? $draw->requested_count : 0 }}</td>
                                <td>
                                    @if ($draw->dispatch_deadline_at !== null)
                                        <a href="{{ route('admin.draws.status', [$event, $draw]) }}">Notification status</a>
                                    @else
                                        {{ $draw->outcome === 'completed' ? 'Completed' : 'Insufficient entries' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-tg-ui::app.table-region>
        @endif
    </x-tg-ui::app.panel>
    <x-staff-pagination :paginator="$draws" />
</x-staff-layout>
