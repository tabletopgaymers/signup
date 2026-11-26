{{-- Use in the shared layout. Shows the environment and optionally discloses known release identity. --}}
@php
    $label = match (app()->environment()) {
        'local' => 'LOCAL',
        'development' => 'REMOTE DEV',
        default => null,
    };
    $branch = config('release.branch');
    $revision = config('release.revision');
    $shortRevision = is_string($revision) && preg_match('/\A[0-9a-f]{40}\z/i', $revision)
        ? substr($revision, 0, 7)
        : null;
@endphp
@if ($label && config('release.indicator'))
    <footer class="release">
        @if ($branch || $shortRevision)
            <details>
                <summary>{{ $label }}</summary>
                <p>{{ implode(' · ', array_filter([$branch, $shortRevision])) }}</p>
            </details>
        @else
            <span>{{ $label }}</span>
        @endif
    </footer>
@endif
