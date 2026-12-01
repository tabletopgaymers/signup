{{-- Present the explicit giveaway choice and preserve a stale attempt until the attendee chooses again. --}}
@props(['events', 'choice'])
<fieldset id="giveaway_answer" class="registration-choice-section">
    <legend>Convention Giveaway</legend>
    @if ($events->isNotEmpty())
        <p>
            @if ($events->count() === 1)
                @php($convention = $events->first())
                We are currently at <strong>{{ $convention->name }}@if (filled($convention->location)) in {{ $convention->location }}@endif</strong> and are holding a giveaway for prizes donated by our partners.
            @else
                We are currently at <strong>multiple conventions</strong> where we are holding giveaways for prizes donated by our partners.
            @endif
            Prizes must be claimed at the convention.
        </p>
    @endif
    <div class="giveaway-choices">
        @foreach ($events as $event)
            <label class="checkbox-field">
                <input type="radio" name="giveaway_choice" value="{{ $event->id }}" @checked((string) $event->id === $choice) required>
                <span>Enter me in the giveaway at {{ $event->name }}</span>
            </label>
        @endforeach
        <label class="checkbox-field">
            <input type="radio" name="giveaway_choice" value="0" @checked($choice === '0') required>
            <span>I'm not interested in the {{ $events->count() > 1 ? 'giveaways' : 'giveaway' }}</span>
        </label>
    </div>
    @error('selected_event_id') <p class="field-error" id="selected_event_id">{{ $message }}</p> @enderror
    @error('giveaway_answer') <p class="field-error">{{ $message }}</p> @enderror
</fieldset>
