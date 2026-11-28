{{-- Present the explicit giveaway choice and preserve a stale attempt until the attendee chooses again. --}}
@props(['events', 'selection'])
<fieldset id="giveaway_answer">
    <legend>Convention giveaway</legend>
    @if ($events->isNotEmpty())
        <p>Prizes must be claimed at the convention.</p>
        <label class="checkbox-field">
            <input type="radio" name="giveaway_answer" value="1" @checked((string) old('giveaway_answer') === '1') required>
            <span>Yes, enter the giveaway</span>
        </label>
    @endif
    <label class="checkbox-field">
        <input type="radio" name="giveaway_answer" value="0" @checked((string) old('giveaway_answer') === '0') required>
        <span>No, submit without entering</span>
    </label>
    @if ($events->isNotEmpty())
        <div class="form-field giveaway-event">
            <label for="selected_event_id">Giveaway event</label>
            <select id="selected_event_id" name="selected_event_id"
                @error('selected_event_id') aria-invalid="true" aria-describedby="selected-event-error" @enderror>
                <option value="">Choose an open giveaway</option>
                @foreach ($events as $event)
                    <option value="{{ $event->id }}" @selected((string) $event->id === $selection)>{{ $event->name }}</option>
                @endforeach
            </select>
            @error('selected_event_id') <p class="field-error" id="selected-event-error">{{ $message }}</p> @enderror
        </div>
    @elseif ($errors->has('selected_event_id'))
        <p class="field-error" id="selected_event_id">{{ $errors->first('selected_event_id') }}</p>
    @endif
    @error('giveaway_answer') <p class="field-error">{{ $message }}</p> @enderror
</fieldset>
