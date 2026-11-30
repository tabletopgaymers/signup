<x-staff-layout title="Confirm giveaway draw">
    <x-tg-ui::app.page-heading title="Confirm giveaway draw" />
    <x-tg-ui::app.panel :heading="$event->name">
        <p>{{ ucfirst($kind) }} draw for {{ $count }} {{ $count === 1 ? 'winner' : 'winners' }}.</p>
        @if ($kind === 'final')
            <p>If this draw succeeds, it closes public entry for this event and freezes the pool for supplemental draws. Ribbon registration stays open.</p>
        @elseif ($kind === 'supplemental')
            <p>This draw uses the pool frozen by the final draw and excludes earlier winners.</p>
        @endif
        @if ($stock)
            <form method="post" action="{{ route('admin.draws.confirm', $event) }}">
                @csrf
                <input type="hidden" name="preview" value="1">
                <input type="hidden" name="kind" value="{{ $kind }}">
                <input type="hidden" name="count" value="{{ $count }}">
                <x-winner-message-editor :subject="$message['subject'] ?? $stock->subject" :html="$message['html'] ?? $stock->html" :draft="$draft ?? null" :validation-errors="$errors" />
                <x-tg-ui::app.action type="submit">Preview message</x-tg-ui::app.action>
            </form>
        @endif
        @if ($preview)
            <h2>Message preview</h2>
            <p>Uses a sample winner’s name. Only this previewed message will be sent.</p>
            <p><strong>{{ $preview['subject'] }}</strong></p>
            {{-- The body was sanitized on the server and replacements were HTML-escaped. --}}
            {!! $preview['html'] !!}
        @endif
        @if ($confirmation !== null)
            <form method="post" action="{{ route('admin.draws.store', $event) }}">
                @csrf
                <input type="hidden" name="request_id" value="{{ $requestId }}">
                <input type="hidden" name="kind" value="{{ $kind }}">
                <input type="hidden" name="count" value="{{ $count }}">
                <input type="hidden" name="confirmation" value="{{ $confirmation }}">
                @if ($message)
                    <input type="hidden" name="subject" value="{{ $message['subject'] }}">
                    <textarea hidden name="html">{{ $message['html'] }}</textarea>
                @endif
                <div class="app-actions">
                    <x-tg-ui::app.action variant="primary" type="submit">Confirm draw</x-tg-ui::app.action>
                    <x-tg-ui::app.action :href="route('admin.draws.index', $event)">Cancel</x-tg-ui::app.action>
                </div>
            </form>
        @else
            <x-tg-ui::app.action :href="route('admin.draws.index', $event)">Cancel</x-tg-ui::app.action>
        @endif
    </x-tg-ui::app.panel>
</x-staff-layout>
