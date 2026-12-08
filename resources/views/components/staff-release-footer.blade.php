{{-- Staff footer uses release metadata supplied by the deployed app. The public release indicator is independent. --}}
@php
    $environment = match (config('app.env')) {
        'local' => ['local', 'Local Development'],
        'development' => ['development', 'Development'],
        'testing' => ['testing', 'Testing'],
        'stage', 'staging' => ['staging', 'Stage Testing'],
        default => null,
    };
    $branch = config('release.branch');
    $revision = config('release.revision');
    $fullCommit = is_string($revision) && preg_match('/\A[0-9a-f]{40}\z/i', $revision) ? $revision : null;
    $shortCommit = $fullCommit === null ? null : substr($fullCommit, 0, 7);
    $version = implode(' · ', array_filter([$branch, $shortCommit]));
    $copy = filled($branch) && $fullCommit !== null ? implode("\n", [
        'Repository = '.config('release.repository'),
        'Branch = '.$branch,
        'Commit = '.$fullCommit,
        'Short commit = '.$shortCommit,
    ]) : null;
@endphp
<div>
    <span>TG Signup</span>
    @if ($environment)
        <span class="app-footer-environment app-environment-{{ $environment[0] }}">{{ $environment[1] }}</span>
    @endif
</div>
@if ($copy)
    <div class="app-footer-version">
        <button type="button" class="app-action app-action-secondary app-action-small" data-copy-release="{{ $copy }}" aria-label="Copy version details for {{ $version }}">{{ $version }}</button>
        <span role="status" data-copy-release-status></span>
    </div>
@elseif ($version !== '')
    <span class="app-footer-version">{{ $version }}</span>
@endif
