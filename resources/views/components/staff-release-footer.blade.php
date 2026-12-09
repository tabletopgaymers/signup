{{-- Contents of the TG UI staff footer. A caller may pass a Preparation ID validated by ReleaseMetadata. --}}
@props(['preparationId' => null])
@php
    $environment = config('app.env');
    $environmentLabel = match ($environment) {
        'local' => 'Local Development',
        'development' => 'Development',
        'stage', 'staging' => 'Stage Testing',
        'testing' => 'Testing',
        default => '',
    };
    ['branch' => $branch, 'revision' => $revision, 'modified' => $modified] = \App\Support\ReleaseMetadata::forFooter();
    $short = preg_match('/\A[0-9a-f]{40,64}\z/i', $revision) ? substr($revision, 0, 7) : $revision;
    $version = implode(' · ', array_filter([$branch, $short])) ?: 'Version unavailable';
    $copyLines = [
        'Git Repo: '.config('release.repository'),
        'Branch: '.($branch ?: 'Unavailable').($modified ? ' (modified)' : ''),
        'Commit: '.($revision ?: 'Unavailable'),
        'Short: '.($short ?: 'Unavailable'),
    ];
    if ($preparationId !== null) {
        $copyLines[] = 'Preparation ID: '.$preparationId;
    }
    $copyText = implode("\n", $copyLines);
@endphp
<div data-release-footer @class(['app-footer-content', 'app-footer-with-preparation' => $preparationId !== null])>
    <span>TG Signup
        @if ($environmentLabel !== '')
            · <strong class="app-footer-environment app-environment-{{ $environment }}">{{ $environmentLabel }}</strong>
        @endif
    </span>
    @if ($preparationId !== null)
        <x-tg-ui::app.action control="copy" class="app-footer-preparation" data-release-copy="{{ $preparationId }}" aria-label="Copy Preparation ID">Preparation ID · <span class="app-preparation-id">{{ $preparationId }}</span></x-tg-ui::app.action>
    @endif
    <x-tg-ui::app.action control="copy" class="app-footer-version" :data-release-copy="$copyText" aria-label="Copy Git version information">{{ $version }}@if ($modified) · <strong class="app-release-modified">modified</strong>@endif</x-tg-ui::app.action>
    <span class="staff-release-copy-status" data-release-copy-status role="status"></span>
</div>
