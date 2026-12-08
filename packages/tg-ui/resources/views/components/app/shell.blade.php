{{-- The optional navigationBrand slot is shown above the desktop and mobile navigation. --}}
@props(['title', 'appName' => null, 'density' => 'standard', 'navigation' => []])
@php
    $appName ??= config('app.name');
    $density = in_array($density, ['compact', 'standard', 'spacious'], true) ? $density : 'standard';
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ $appName }}</title>
    <x-tg-ui::assets bundle="app" />
    {{ $head ?? '' }}
</head>
<body class="app-shell" data-density="{{ $density }}">
    <a class="app-skip" href="#app-main">Skip to content</a>
    <div @class(['app-body', 'app-body-without-navigation' => !$navigation])>
        @if($navigation)
            <aside class="app-sidebar">
                {{ $navigationBrand ?? '' }}
                <x-tg-ui::app.navigation :links="$navigation" label="Main navigation" />
            </aside>
        @endif
        <div class="app-main-column">
            <x-tg-ui::app.header>
                @if(! $navigation || ! isset($navigationBrand))
                    <strong>{{ $appName }}</strong>
                @endif
                @if($navigation || isset($headerActions))
                    <div class="app-header-actions">
                        @if($navigation)
                            <x-tg-ui::app.action id="app-nav-open" aria-haspopup="dialog" aria-controls="app-nav-dialog" aria-expanded="false" hidden>☰ Menu</x-tg-ui::app.action>
                        @endif
                        {{ $headerActions ?? '' }}
                    </div>
                @endif
            </x-tg-ui::app.header>
            <div class="app-workspace">
                <main id="app-main" class="app-main" tabindex="-1">{{ $slot }}</main>
                @isset($footer)<footer class="app-footer">{{ $footer }}</footer>@endisset
            </div>
        </div>
    </div>
    @if($navigation)
        <dialog id="app-nav-dialog" class="app-nav-dialog" aria-label="Menu">
            <div class="app-drawer-heading"><x-tg-ui::app.action id="app-nav-close" autofocus>Close menu</x-tg-ui::app.action></div>
            {{ $navigationBrand ?? '' }}
            <x-tg-ui::app.navigation :links="$navigation" label="Mobile navigation" />
        </dialog>
    @endif
    <x-tg-ui::app.confirmation-dialog />
    <x-tg-ui::app.action-templates />
    <x-tg-ui::app.status-badge-config />
</body>
</html>
