{{-- Load the named TG UI bundle through the host build when configured, otherwise use the published package files. --}}
@props(['bundle'])
@if (config('tg-ui.vite_assets'))
    @vite(["packages/tg-ui/public/{$bundle}.css", "packages/tg-ui/public/{$bundle}.js"])
@else
    <link rel="stylesheet" href="{{ asset("vendor/tg-ui/{$bundle}.css") }}">
    <script type="module" src="{{ asset("vendor/tg-ui/{$bundle}.js") }}"></script>
@endif
