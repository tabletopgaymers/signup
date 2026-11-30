{{-- Shared subject and Quill body fields. Pass only sanitized HTML as the initial rich-text value. --}}
@props(['subject', 'html', 'draft' => null, 'validationErrors' => null])
@php
    $validationErrors ??= $errors;
    $draft ??= $validationErrors->hasAny(['subject', 'html']) ? ['subject' => old('subject'), 'html' => old('html')] : null;
    $subject = is_string($draft['subject'] ?? null) ? $draft['subject'] : $subject;
    $html = is_string($draft['html'] ?? null) ? $draft['html'] : $html;
@endphp
@if ($draft === null)
    @vite('resources/js/winner-message.js')
@endif
<p id="winner-message-codes">
    Available in the subject and body, with any capitalization:
    @foreach (\App\Services\WinnerMessage::CODES as $code)
        <code>[[{{ $code }}]]</code>{{ $loop->last ? '.' : ',' }}
    @endforeach
</p>
<x-tg-ui::app.field name="subject" for="winner-message-subject" label="Subject" :error="$validationErrors->first('subject')">
    <input id="winner-message-subject" name="subject" type="text" maxlength="200" required value="{{ $subject }}" aria-describedby="winner-message-codes">
</x-tg-ui::app.field>
<div @if ($draft === null) data-winner-message @endif>
    <div class="app-field">
        <label id="winner-message-body-label" for="winner-message-body">Message body</label>
        @if ($draft !== null)
            <p>Correct the highlighted fields. The draft body is shown as HTML.</p>
        @endif
        <textarea id="winner-message-body" name="html" required rows="8" maxlength="{{ \App\Services\WinnerMessage::MAX_HTML_LENGTH }}" aria-describedby="winner-message-codes{{ $validationErrors->has('html') ? ' winner-message-body-error' : '' }}">{{ $html }}</textarea>
        @if ($error = $validationErrors->first('html'))
            <p role="alert" id="winner-message-body-error">{{ $error }}</p>
        @endif
    </div>
</div>
