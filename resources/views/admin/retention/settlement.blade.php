<x-staff-layout title="Settle retirement hold">
    <x-tg-ui::app.page-heading title="Settle retirement hold" :description="$event->name" />
    <x-tg-ui::app.panel :heading="'Notification #'.$notification->id">
        <p>Provider acceptance is uncertain. Settling this hold records a retirement decision and preserves the saved status and attempt history.</p>
        <ul>
        @foreach ($attempts as $attempt)
            <li>Attempt {{ $attempt->attempt_number }} · {{ $attempt->outcome }} · {{ $attempt->finished_at }} UTC</li>
        @endforeach
        </ul>
        @error('review')
            <p role="alert">{{ $message }}</p>
        @enderror
        <form method="post" action="{{ route('admin.retirement.settlement.store', [$event, $notification]) }}">
            @csrf
            <input type="hidden" name="review" value="{{ $digest }}">
            <label><input type="checkbox" name="confirm" value="1" required> I reviewed this uncertain notification and approve settling its retirement hold.</label>
            <x-tg-ui::app.action type="submit" variant="danger">Settle retirement hold</x-tg-ui::app.action>
            <x-tg-ui::app.action :href="route('admin.retirement.select', $event)">Cancel</x-tg-ui::app.action>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
