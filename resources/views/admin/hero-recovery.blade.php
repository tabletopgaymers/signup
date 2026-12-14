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

    <h2>Registration email recovery</h2>
    @if ($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    <x-tg-ui::app.panel-stack>
        @forelse ($messages as $message)
            @php($attempt = $message->attempts->sortByDesc('id')->first())
            <x-tg-ui::app.panel :heading="'Registration #'.$message->response->registration_id">
                <p>{{ $message->kind === 'receipt' ? 'Confirmation' : 'Hero follow-up' }} · {{ $message->state }}</p>
                @if (! $attempt && $message->state === 'held' && ($message->kind === 'receipt' || $message->link_held) && \App\Services\RegistrationMail::enabled())
                    <form method="post" action="{{ route('admin.hero-recovery.cancel-unsent', $message) }}">
                        @csrf
                        <p><label><input type="checkbox" name="confirmed" required> I reviewed the {{ $message->kind === 'receipt' ? 'unsupported recipient address' : 'withheld link' }}. No send was attempted.</label></p>
                        <x-tg-ui::app.action type="submit">Cancel unsent {{ $message->kind === 'receipt' ? 'confirmation' : 'follow-up' }}</x-tg-ui::app.action>
                    </form>
                @elseif ($attempt && ! $attempt->resolved_at && \App\Services\RegistrationMail::enabled())
                    @php($header = $message->response->transport === 'graph' ? 'x-signup-correlation' : 'Message-ID')
                    <p>{{ $header }} <code>{{ $attempt->correlation_id }}@tabletopgaymers.org</code></p>
                    <form method="post" action="{{ route('admin.hero-recovery.resolve', $attempt) }}">
                        @csrf
                        <p><label>Verified {{ $header }} <input name="correlation" required autocomplete="off"></label></p>
                        <p><label><input type="checkbox" name="confirmed" required> I checked the transport record for this exact attempt.</label></p>
                        @if ($message->state === 'uncertain')
                            <p><label><input type="radio" name="decision" value="accepted" required> Confirm accepted</label></p>
                            @unless ($message->attempts->contains('resolution', 'retry'))
                                <p><label><input type="radio" name="decision" value="retry" required> Confirmed undelivered, retry once</label></p>
                            @endunless
                        @endif
                        <p><label><input type="radio" name="decision" value="cancel" required> Confirmed undelivered, cancel</label></p>
                        <x-tg-ui::app.action type="submit">Record decision</x-tg-ui::app.action>
                    </form>
                @else
                    <p>Delivery held for review.</p>
                @endif
            </x-tg-ui::app.panel>
        @empty
            <p>No registration emails need reconciliation.</p>
        @endforelse
    </x-tg-ui::app.panel-stack>
    {{ $messages->links() }}
</x-staff-layout>
