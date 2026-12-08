<x-staff-layout title="Registrations">
    <x-tg-ui::app.page-heading title="Registrations">
        <x-slot:actions>
            <x-tg-ui::app.action :href="route('admin.registrations.export')">Download CSV</x-tg-ui::app.action>
        </x-slot:actions>
    </x-tg-ui::app.page-heading>

    @if ($registrations->isEmpty())
        <x-tg-ui::app.panel><p>No registrations on this page.</p></x-tg-ui::app.panel>
    @else
        <x-tg-ui::app.table-region label="Ribbon registrations">
            <table>
                <thead>
                    <tr>
                        @can('prune', \App\Models\Registration::class)
                            <th scope="col">ID</th>
                        @endcan
                        <th scope="col">Accepted (UTC)</th>
                        <th scope="col">Name</th>
                        <th scope="col">Email</th>
                        <th scope="col">Newsletter</th>
                        <th scope="col">Where they heard</th>
                        <th scope="col">What led them here</th>
                        <th scope="col">Comments</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($registrations as $registration)
                        <tr>
                            @can('prune', \App\Models\Registration::class)
                                <td>{{ $registration->id }}</td>
                            @endcan
                            <td>{{ $registration->accepted_at->utc()->format('Y-m-d H:i:s') }}</td>
                            <td>{{ $registration->first_name }} {{ $registration->last_name }}</td>
                            <td>{{ $registration->email }}</td>
                            <td>{{ $registration->newsletter ? 'Yes' : 'No' }}</td>
                            <td>
                                @if ($registration->referral_other)
                                    Other
                                    @if ($registration->referral_other_detail)
                                        <br>{{ $registration->referral_other_detail }}
                                    @endif
                                @else
                                    {{ $registration->referral_event_name }}
                                @endif
                            </td>
                            <td>
                                {{ $registration->sourceLabel() }}
                                @if ($registration->source_other_detail)
                                    <br>{{ $registration->source_other_detail }}
                                @endif
                            </td>
                            <td>{{ $registration->comments }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-tg-ui::app.table-region>
    @endif
    <x-staff-pagination :paginator="$registrations" />
</x-staff-layout>
