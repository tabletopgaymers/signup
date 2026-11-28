<x-tg-ui::app.table-region :label="$tableLabel">
@if($tableSections ?? false)
    <x-slot:header>
        <x-tg-ui::app.heading-row variant="table" class="app-table-panel-toolbar">
            <p class="app-table-panel-copy">Available inventory by category and collection.</p>
            <div class="app-actions"><x-tg-ui::app.action variant="new" type="button" /></div>
        </x-tg-ui::app.heading-row>
    </x-slot:header>
@endif
<table><thead><tr><th>Item</th><th class="number">Available</th><th class="number">Central</th></tr></thead><tbody>
    <tr class="collection-heading"><th colspan="3">Ribbon : Pronoun</th></tr>
    <tr><td class="app-grouped-item"><a href="{{ $itemLink }}">They/Them</a></td><td class="number">250</td><td class="number">200</td></tr>
    <tr><td class="app-grouped-item"><a href="{{ $itemLink }}">Any/All</a></td><td class="number">120</td><td class="number">100</td></tr>
    <tr class="collection-heading"><th colspan="3">Button : Standard</th></tr>
    <tr><td class="app-grouped-item"><a href="{{ $itemLink }}">Ally</a></td><td class="number">75</td><td class="number">50</td></tr>
</tbody></table>
@if($tableSections ?? false)
    <x-slot:footer>
        <x-tg-ui::app.heading-row variant="table" class="app-table-panel-toolbar">
            <p class="app-field-help app-table-panel-copy">3 items · Fictional quantities for this example.</p>
            <div class="app-actions"><x-tg-ui::app.action type="button">Download CSV</x-tg-ui::app.action></div>
        </x-tg-ui::app.heading-row>
    </x-slot:footer>
@endif
</x-tg-ui::app.table-region>
