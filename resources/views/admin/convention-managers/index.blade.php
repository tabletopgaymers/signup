<x-staff-layout title="Convention Managers">
    <x-tg-ui::app.page-heading title="Convention Managers" description="Officers appear here after their first successful sign-in." />

    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @error('granted')
        <p role="alert">{{ $message }}</p>
    @enderror

    <x-tg-ui::app.table-region label="Officer access">
        <table>
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Access</th>
                    <th scope="col">Change access</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($officers as $officer)
                    <tr>
                        <td>{{ $officer->name }}</td>
                        <td>{{ $officer->email }}</td>
                        <td>{{ $officer->isFixedAdministrator() ? 'Fixed administrator' : ($officer->is_convention_manager ? 'Convention Manager' : 'Officer') }}</td>
                        <td>
                            @can('changeConventionManager', $officer)
                                <form method="post" action="{{ route('admin.convention-managers.update', $officer) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="granted" value="{{ $officer->is_convention_manager ? '0' : '1' }}">
                                    <x-tg-ui::app.action type="submit" size="small" :variant="$officer->is_convention_manager ? 'danger' : 'primary'"
                                        :aria-label="($officer->is_convention_manager ? 'Revoke manager access from ' : 'Grant manager access to ').$officer->name">
                                        {{ $officer->is_convention_manager ? 'Revoke manager access' : 'Grant manager access' }}
                                    </x-tg-ui::app.action>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-tg-ui::app.table-region>
    <x-staff-pagination :paginator="$officers" />
</x-staff-layout>
