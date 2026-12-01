@php
    $title = $event->exists ? 'Edit event' : 'Create event';
    $fieldValue = fn (string $field, mixed $default = null): string => is_scalar($value = old($field, $default)) ? (string) $value : '';
@endphp
<x-staff-layout :$title>
    <x-tg-ui::app.page-heading :$title>
        <x-slot:actions>
            <x-tg-ui::app.action :href="route('admin.events.index')">Back to events</x-tg-ui::app.action>
        </x-slot:actions>
    </x-tg-ui::app.page-heading>

    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif

    <x-tg-ui::app.panel>
        <form method="post" action="{{ $event->exists ? route('admin.events.update', $event) : route('admin.events.store') }}">
            @csrf
            @if ($event->exists)
                @method('PATCH')
            @endif
            <x-tg-ui::app.field name="name" for="name" label="Event name">
                <input id="name" name="name" value="{{ $fieldValue('name', $event->name) }}" maxlength="150" required>
            </x-tg-ui::app.field>
            <x-tg-ui::app.field name="location" for="location" label="Location">
                <input id="location" name="location" value="{{ $fieldValue('location', $event->location) }}" maxlength="150">
            </x-tg-ui::app.field>
            <x-tg-ui::app.field name="start_date" for="start_date" label="Start date">
                <input id="start_date" name="start_date" type="date" value="{{ $fieldValue('start_date', $event->start_date) }}" required>
            </x-tg-ui::app.field>
            <x-tg-ui::app.field name="stop_date" for="stop_date" label="Stop date" help="The giveaway includes the entire stop date in this time zone.">
                <input id="stop_date" name="stop_date" type="date" value="{{ $fieldValue('stop_date', $event->stop_date) }}" required>
            </x-tg-ui::app.field>
            <x-tg-ui::app.field name="timezone" for="timezone" label="Time zone">
                <select id="timezone" name="timezone" required>
                    @foreach ($timezones as $timezone)
                        <option value="{{ $timezone }}" @selected(old('timezone', $event->timezone ?? 'UTC') === $timezone)>{{ $timezone }}</option>
                    @endforeach
                </select>
            </x-tg-ui::app.field>
            <x-tg-ui::app.field name="giveaway_enabled" for="giveaway_enabled" label="Giveaway"
                help="Before a final draw, enabling the giveaway or moving its start earlier adds eligible existing registrations.">
                <select id="giveaway_enabled" name="giveaway_enabled">
                    <option value="0" @selected($fieldValue('giveaway_enabled', (int) $event->giveaway_enabled) === '0')>Disabled</option>
                    <option value="1" @selected($fieldValue('giveaway_enabled', (int) $event->giveaway_enabled) === '1')>Enabled</option>
                </select>
            </x-tg-ui::app.field>
            @if ($event->exists)
                <p>Referral link <a href="{{ route('registrations.create', ['convention' => $event->slug]) }}">{{ $event->slug }}</a></p>
            @endif
            <div class="app-actions">
                <x-tg-ui::app.action variant="primary" type="submit">Save event</x-tg-ui::app.action>
            </div>
        </form>
    </x-tg-ui::app.panel>
</x-staff-layout>
