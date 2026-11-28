@props(['name', 'label', 'type' => 'text', 'maxlength', 'autocomplete' => null, 'required' => false])

<div class="form-field">
    <label for="{{ $name }}">{{ $label }}</label>
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" maxlength="{{ $maxlength }}"
           value="{{ is_string(old($name)) ? old($name) : '' }}"
           @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
           @if ($required) required @endif
           @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror>
    @error($name) <p class="field-error" id="{{ $name }}-error">{{ $message }}</p> @enderror
</div>
