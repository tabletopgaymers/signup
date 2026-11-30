<x-staff-layout title="Winner message">
    <x-tg-ui::app.page-heading title="Winner message" />
    <x-tg-ui::app.panel heading="Stock message">
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        <p>Officers start with a copy of this message for each draw.</p>
        <form method="post" action="{{ route('admin.winner-message.update') }}">
            @csrf
            @method('PUT')
            <x-winner-message-editor :subject="$template->subject" :html="$template->html" />
            <x-tg-ui::app.action variant="primary" type="submit">Save stock message</x-tg-ui::app.action>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
