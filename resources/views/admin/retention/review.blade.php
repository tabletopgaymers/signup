<x-staff-layout :title="$event ? 'Retire giveaway' : 'Download and prune records'">
    <x-tg-ui::app.page-heading :title="$event ? 'Retire giveaway' : 'Download and prune records'" :description="$event?->name" />

    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @error('selection')
        <p role="alert">{{ $message }}</p>
    @enderror
    @error('confirm')
        <p role="alert">{{ $message }}</p>
    @enderror

    @php($parameters = $event ? [$event] : [])
    <x-tg-ui::app.panel heading="Select records">
        @if ($event?->retired_at !== null)
            <p>This giveaway is retired. Review any remaining records before trying removal again.</p>
        @elseif ($event)
            <p>Retirement closes giveaway entry, draws and follow-ups. The convention stays available as a referral.</p>
        @endif
        <form method="post" action="{{ route($routePrefix.'.preview', $parameters) }}">
            @csrf
            <x-tg-ui::app.field name="registration_ids" for="retention-registration-ids" label="Registration IDs">
                <input name="registration_ids" id="retention-registration-ids" maxlength="6500"
                    value="{{ is_string(old('registration_ids')) ? old('registration_ids') : implode(', ', $ids ?? []) }}"
                    @required(! $event)>
            </x-tg-ui::app.field>
            <p>Separate IDs with commas. @if ($event) Leave blank to preserve registrations while removing the giveaway records. @endif</p>
            <x-tg-ui::app.action type="submit" variant="primary">Review selection</x-tg-ui::app.action>
        </form>
    </x-tg-ui::app.panel>

    @isset($review)
        <x-tg-ui::app.panel heading="Review affected records">
            @foreach ($review['rows'] as $group => $rows)
                <details>
                    <summary>{{ $group }} · {{ $rows->count() }}</summary>
                    @if ($rows->isNotEmpty())
                        <ul>
                            @foreach ($rows as $row)
                                <li>#{{ $row->id }} @if ($row instanceof \App\Models\Registration) {{ $row->first_name }} {{ $row->last_name }} · {{ $row->email }} @elseif ($row->registration_id) · registration #{{ $row->registration_id }} @endif</li>
                            @endforeach
                        </ul>
                    @endif
                </details>
            @endforeach
            @if ($review['newsletterPlan'] !== [])
                <h3>Newsletter changes</h3>
                <x-tg-ui::app.table-region label="Reviewed newsletter changes">
                    <table>
                        <thead><tr><th>Work ID</th><th>Action</th><th>Old latest ID</th><th>New latest ID</th><th>Old handled ID</th><th>New handled ID</th></tr></thead>
                        <tbody>
                            @foreach ($review['newsletterPlan'] as $plan)
                                <tr>
                                    <td>{{ $plan['work_id'] }}</td><td>{{ $plan['action'] }}</td>
                                    <td>{{ $plan['old_latest_id'] ?? '—' }}</td><td>{{ $plan['new_latest_id'] ?? '—' }}</td>
                                    <td>{{ $plan['old_handled_id'] ?? '—' }}</td><td>{{ $plan['new_handled_id'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-tg-ui::app.table-region>
            @endif
            @if ($event?->retired_at !== null)
                @foreach ($review['rows']['Notifications'] as $notification)
                    @if ($notification->send_state === 'uncertain' && $notification->retirement_settled_at === null)
                        @can('settleRetirement', [$event, $notification])
                            <p><a href="{{ route('admin.retirement.settlement.review', [$event, $notification]) }}">Review settlement for notification #{{ $notification->id }}</a></p>
                        @endcan
                    @endif
                @endforeach
            @endif
            @foreach ($review['blockers'] as $blocker)
                <p role="status">{{ $blocker }}</p>
            @endforeach
            <form method="post" action="{{ route($routePrefix.'.download', $parameters) }}">
                @csrf
                <input type="hidden" name="registration_ids" value="{{ implode(',', $ids) }}">
                <input type="hidden" name="review" value="{{ $review['digest'] }}">
                <x-tg-ui::app.action type="submit">Download reviewed CSV</x-tg-ui::app.action>
            </form>
            @if ($event || $review['blockers'] === [])
                <form method="post" action="{{ route($routePrefix.'.destroy', $parameters) }}">
                    @csrf
                    <input type="hidden" name="registration_ids" value="{{ implode(',', $ids) }}">
                    <input type="hidden" name="review" value="{{ $review['digest'] }}">
                    <label>
                        <input type="checkbox" name="confirm" value="1" required>
                        I downloaded this selection and confirm
                        {{ $event ? 'retirement and removal of the reviewed giveaway records after work is settled.' : 'removal of the reviewed records.' }}
                    </label>
                    <x-tg-ui::app.action type="submit" variant="danger">{{ $event ? 'Confirm retirement' : 'Remove reviewed records' }}</x-tg-ui::app.action>
                </form>
            @endif
            <x-tg-ui::app.action :href="route($routePrefix.'.select', $parameters)">Cancel</x-tg-ui::app.action>
        </x-tg-ui::app.panel>
    @endisset
</x-staff-layout>
