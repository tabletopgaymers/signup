{{--
Use for a standalone printable document. Supply the visible title and optionally a separate browser-tab title. The layout includes shared print styling and a screen-only Print button. Pass additional stylesheet URLs when a document needs them.

## Slots

The default slot contains the material that follows the title.

--}}@props(['title', 'documentTitle' => null, 'bodyClass' => '', 'styles' => []])
<!doctype html>
<html lang="en"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $documentTitle ?? $title }}</title>
    <link rel="stylesheet" href="{{ asset('vendor/tg-ui/print.css') }}">
    @foreach($styles as $style)<link rel="stylesheet" href="{{ $style }}">@endforeach
    <script type="module" src="{{ asset('vendor/tg-ui/print.js') }}"></script>
</head><body class="print-page {{ $bodyClass }}"><main>
    <div class="print-title"><h1>{{ $title }}</h1><x-tg-ui::app.action type="button" size="small" class="print-screen-only" data-print-document>Print</x-tg-ui::app.action></div>
    {{ $slot }}
</main></body></html>
