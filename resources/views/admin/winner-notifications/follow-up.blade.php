<x-staff-layout title="Winner follow-up">
    <x-tg-ui::app.page-heading title="Winner follow-up" :description="$draw->event_name" />
    <x-tg-ui::app.panel :heading="$winner->first_name.' '.$winner->last_name">
        <p>To {{ $winner->email }}</p>
        <p>Send a separate email. Check the original message’s status before resending.</p>
        <form method="post" action="{{ route('admin.draws.follow-up.store', [$event, $draw, $winner]) }}">
            @csrf
            <input type="hidden" name="request_key" value="{{ $requestId }}">
            <x-winner-message-editor subject="" html="" />
            <div class="app-actions">
                <x-tg-ui::app.action variant="primary" type="submit">Queue follow-up</x-tg-ui::app.action>
                <x-tg-ui::app.action :href="route('admin.draws.status', [$event, $draw])">Cancel</x-tg-ui::app.action>
            </div>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
