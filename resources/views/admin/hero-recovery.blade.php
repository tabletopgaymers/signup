<x-staff-layout title="Hero recovery">
    <x-tg-ui::app.page-heading title="Hero recovery" description="Review held requests with Hero before retrying. Each registration permits one officer retry after 24 hours and before seven days." />
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @error('reconciled')
        <p role="alert">{{ $message }}</p>
    @enderror
    @unless (\App\Models\RegistrationResponse::workEnabled())
        <p>Hero retries are disabled.</p>
    @endunless
    <x-tg-ui::app.panel-stack>
        @forelse ($holds as $hold)
            <x-tg-ui::app.panel :heading="'Registration #'.$hold->registration_id">
                <p>XP event {{ $hold->hero_event_id ?: 'generic' }} · {{ $hold->hero_attempts }} attempts · {{ str_replace('_', ' ', $hold->hero_error) }}</p>
                @if ($hold->hero_retry_outcome)
                    <p>Officer retry {{ str_replace('_', ' ', $hold->hero_retry_outcome) }}</p>
                @elseif ($hold->retryAvailable())
                    <form method="post" action="{{ route('admin.hero-recovery.retry', $hold->id) }}">
                        @csrf
                        <label><input type="checkbox" name="reconciled" required> I reconciled this request with Hero and verified that replay is safe.</label>
                        <x-tg-ui::app.action type="submit" size="small">Retry once</x-tg-ui::app.action>
                    </form>
                @else
                    <p>Retry unavailable. Review the hold and any earlier requests with Hero.</p>
                @endif
            </x-tg-ui::app.panel>
        @empty
            <p>No held Hero requests.</p>
        @endforelse
    </x-tg-ui::app.panel-stack>
    {{ $holds->links() }}
</x-staff-layout>
