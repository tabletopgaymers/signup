{{--
Use for the primary page heading. Supply title and optionally subtitle or description. The shared application layout normally supplies this heading.

## Slots

Use the optional breadcrumb, status, and actions slots. The title can also be supplied as a named slot.

--}}@props(['title', 'subtitle' => null, 'description' => null])
@isset($breadcrumb)<nav class="app-breadcrumb" aria-label="Breadcrumb">{{ $breadcrumb }}</nav>@endisset
<x-tg-ui::app.heading-row variant="page" {{ $attributes->class(['app-page-heading']) }}>
    <div><div class="app-title-row"><h1>{{ $title }}</h1>{{ $status ?? '' }}</div><x-tg-ui::app.page-subtitle :subtitle="$subtitle" />@if($description)<p>{{ $description }}</p>@endif</div>
    @isset($actions)<div class="app-actions">{{ $actions }}</div>@endisset
</x-tg-ui::app.heading-row>
