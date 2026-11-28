@extends('tg-ui::guide.layout')
@section('title', 'Presentation')
@section('intro', 'Typography, spacing, headings and information surfaces.')
@section('guide-content')
<nav class="app-section-nav" aria-label="On this page">
    <a href="#spacing">Spacing</a><a href="#titles">Titles</a><a href="#basic-panel">Basic panel</a><a href="#table-panel">Table panel</a><a href="#columns">Responsive columns</a><a href="#statuses">Status indicators</a>
</nav>
<section class="app-panel-stack" id="spacing" aria-labelledby="spacing-title">
<div class="app-content">
    <h2 id="spacing-title">Spacing and display density</h2>
    <p>Between sections, use the shared <code>app-panel-stack</code> (or <code>x-tg-ui::app.panel-stack</code>): its single <code>--app-section-gap</code> (Compact 10px, Standard 12px, Spacious 14px) separates panels, tables, tab strips and collapsible sections. The page layout supplies the top-level stack; forms and unpadded tab sections containing several panels supply their own. Children have no added outer margins. Hidden sections take no space. Panel gaps, internal panel padding and field/table spacing follow Display Density.</p>
    <p>The host can supply Compact, Standard or Spacious from its own preferences. Use the guide header to preview them. Standard is the default. The shared density settings control panel padding, line height, field spacing and table-row spacing throughout the application.</p>
    <ul>
        <li>Use the shared font family and base font size; do not override them on individual pages or components.</li>
        <li>Use density variables for internal vertical spacing, except the explicitly fixed settings listed below. Use the shared section-gap token between panels.</li>
        <li>Keep consistent panel padding and align action groups with related information. Normal buttons and single-line fields share font size, line height, vertical padding and minimum height across Display Density presets. Horizontal padding remains specific to each control; small buttons and icon controls retain their separate sizing.</li>
        <li>Use the shared heading hierarchy; do not enlarge ordinary text to create headings.</li>
        <li>Let content grow with the page. Avoid internal vertical scrolling for table results.</li>
        <li>Display density belongs to the viewer; print worksheets retain their established spacing.</li>
    </ul>
    <h3>CSS units</h3>
    <p>Use <code>rem</code> for font sizes, spacing and layout dimensions, including responsive breakpoints. Use <code>px</code> for borders, focus strokes, shadows and other fine visual details. Panel/section gaps are an explicit pixel-based exception: 10px Compact, 12px Standard, 14px Spacious. Retain viewport units, percentages, content-relative units such as <code>ch</code>/<code>em</code>, and physical print units where they serve the component. Browser-measured positioning and accessibility/offscreen utility geometry can remain pixels.</p>
    <h3>Settings</h3>
    <p class="app-field-help">This table reads shared CSS tokens for all three presets. Breakpoints are compiled from those same theme tokens; fixed rows and merged cells are detected automatically. The panel-padding and line-height pixel figures are rendered measurements. Relative values remain in rem; rendered measurements use pixels at the current viewport and zoom. Your saved density is unchanged.</p>
</div>
@include('tg-ui::guide.density-settings')
</section>
<x-tg-ui::app.guide-divider />
<section id="titles" aria-labelledby="titles-title">
    <h2 id="titles-title">Titles</h2>
    <p>A page title identifies the page or record. A simple title needs no status or actions.</p>
    <div class="app-heading-row app-heading-row-page app-page-heading"><div class="app-title-row"><h3>Inventory</h3></div></div>
    <h3>Titles with status and actions</h3>
    <p>Request pages keep a consistent page heading and show the request title beneath it as an optional subtitle: uppercase, .875rem, semibold (600), medium grey (#666). Define a <code>subtitle</code> section when extending <code>layout</code>, or pass a subtitle to <code>x-tg-ui::app.page-heading</code>. Omitted/null subtitles display nothing; blank request titles stay hidden until saved. Use the shared <code>x-tg-ui::app.page-subtitle</code> and <code>resources/css/headings.css</code>; do not add page-specific styling. Purchase and Relocation use the same presentation.</p>
    <div class="app-heading-row app-heading-row-page app-page-heading"><div><div class="app-title-row"><h3>Purchase request</h3><x-tg-ui::app.status-badge status="Draft" /></div><x-tg-ui::app.page-subtitle subtitle="Gen Con 2027 supplies" /></div></div>
    <p>Place record status immediately after the title and key actions on the right. Show only actions available to the user; keep the primary action last. Section examples below use lower-level headings to preserve the page hierarchy.</p>
    <div class="app-heading-row app-heading-row-page app-page-heading app-heading-with-actions"><div class="app-title-row"><h3>Pronoun ribbons</h3><x-tg-ui::app.status-badge status="Active" /></div><div class="app-actions"><x-tg-ui::app.action  :href="route('tg-ui.guide.forms')">Edit</x-tg-ui::app.action></div></div>
    <div class="app-heading-row app-heading-row-page app-page-heading app-heading-with-actions"><div class="app-title-row"><h3>Edit collection - Pronoun ribbons</h3><x-tg-ui::app.status-badge status="Active" /></div><div class="app-actions"><x-tg-ui::app.action type="button">Cancel</x-tg-ui::app.action><x-tg-ui::app.action variant="primary" type="button" >Save</x-tg-ui::app.action></div></div>
</section>
<x-tg-ui::app.guide-divider />
<section id="basic-panel" aria-labelledby="basic-panel-title">
    <h2 id="basic-panel-title">Basic panel</h2>
    <div class="app-content">
        <h3>Preparing a collection</h3>
        <p>Give the collection a clear name and description. Its category determines where it appears in the catalog.</p>
        <p>Choose a SKU prefix before adding items. <a href="{{ route('tg-ui.guide.forms') }}">See the form-field examples</a> for input and validation guidance.</p>
    </div>
</section>
<x-tg-ui::app.guide-divider />
<section class="app-panel-stack" id="table-panel" aria-labelledby="table-panel-title">
    <h2 id="table-panel-title">Table panel</h2>
    <p>A table panel presents tabular information without outer padding. Search, filters and surrounding page actions are separate components. Optional header and footer slots can contain brief context or actions specifically associated with the table.</p>
    <h3>Plain table panel</h3>
    <p>All panel and table frames use the shared <code>--app-radius: 8px</code>. Plain tables and tables with optional sections have the same frame and an inner horizontally scrolling body; headers and footers stay outside that scroll region. Tables grow vertically with the page. Field, button, badge and tab shapes remain separate controls.</p>
    @include('tg-ui::guide.table-sample', ['tableLabel' => 'Plain grouped inventory table', 'itemLink' => '#table-panel'])
    <h3>Table panel with optional header and footer</h3>
    <p>Use a header, a footer, both or neither. Their content is unrestricted: headings, descriptions and buttons are examples, not requirements. Omitted slots create no empty sections. Header and footer padding aligns with table cells; the table keeps square internal corners within the rounded outer panel.</p>
    @include('tg-ui::guide.table-sample', ['tableLabel' => 'Grouped inventory table with optional sections', 'tableSections' => true, 'itemLink' => '#table-panel'])
    <h3>Table conventions</h3>
    <ul>
        <li>Use linked record names for navigation. Keep action buttons and disclosure controls outside table rows.</li>
        <li>Keep each cell to a single line of information; put secondary details on the record view. Allow natural wrapping on narrow screens rather than clipping content.</li>
        <li>Column headers use bold text (700) on darker lavender (#e5dfef). Group headers use semibold text (600) on pale lavender (#f4f2f8).</li>
        <li>Use the normal dark text color for group headings; purple indicates a link.</li>
        <li>Indent record names beneath group headers with the shared <code>app-grouped-item</code> style. Its padding comes from <code>--app-grouped-item-padding</code>, so changes apply globally.</li>
    </ul>
    <h3 id="items-table">Shared Items Table</h3>
    <p>Use <code>x-tg-ui::app.items-table</code> inside <code>x-tg-ui::app.table-region</code> for a read-only table of inventory items. The region handles horizontal scrolling.</p>
    <p>Omit <code>columns</code> to show <strong>Item</strong> and <strong>SKU</strong>. To customize the table, pass the entire <code>columns</code> array in display order. A column with no <code>role</code> uses <code>text</code>.</p>
    <x-tg-ui::app.table-region label="Items Table column roles">
        <table>
            <thead><tr><th scope="col">Role</th><th scope="col">Display</th></tr></thead>
            <tbody>
                <tr><th scope="row"><code>item</code></th><td>Item name, linked when the row supplies a URL.</td></tr>
                <tr><th scope="row"><code>sku</code></th><td>SKU in a compact column that stays on one line.</td></tr>
                <tr><th scope="row"><code>number</code></th><td>Right-aligned value in a compact column. Integers use thousands separators.</td></tr>
                <tr><th scope="row"><code>text</code></th><td>Plain text that wraps at word boundaries. This is the default column role.</td></tr>
                <tr><th scope="row"><code>status</code></th><td>Shared status badge in a compact column that stays on one line.</td></tr>
            </tbody>
        </table>
    </x-tg-ui::app.table-region>
    <ul>
        <li>Column headings wrap at word boundaries. At the <code>columns-wide</code> breakpoint (64rem) and below, each heading cell has a 10ch minimum and heading text has a 25ch maximum. Wider screens let headings use the available space.</li>
        <li>Item and text values wrap at word boundaries with a 25ch minimum. SKU, number, and status values stay on one line in compact columns. Body content can make a column wider than its heading.</li>
    </ul>
    @php
        $sampleItems = [
            [
                'item' => ['name' => "I'll Go With You", 'sku' => 'SAMPLE-RIBBON'],
                'group' => ['key' => 'ribbons', 'category' => 'Badge Ribbon', 'collection' => 'Extra'],
                'values' => ['total' => 2740, 'central' => 2490, 'dfw' => 200, 'longLocation' => 50, 'status' => 'Active'],
            ],
            [
                'item' => ['name' => 'Square Terminal w/ Cover & Case #3', 'sku' => 'SAMPLE-TERMINAL'],
                'group' => ['key' => 'payments', 'category' => 'Donation', 'collection' => 'Cash and Payments'],
                'values' => ['total' => 2, 'central' => 1, 'dfw' => 0, 'longLocation' => 1, 'status' => 'Inactive'],
            ],
        ];
        $sampleItemColumns = [
            ...\TabletopGaymers\Ui\View\ItemsTable::DEFAULT_COLUMNS,
            ['key' => 'total', 'label' => 'Total', 'role' => 'number'],
            ['key' => 'central', 'label' => 'Central', 'role' => 'number'],
            ['key' => 'dfw', 'label' => 'DFW', 'role' => 'number'],
            ['key' => 'longLocation', 'label' => 'Longer Location Name', 'role' => 'number'],
            ['key' => 'status', 'label' => 'Status', 'role' => 'status'],
        ];
    @endphp
    <x-tg-ui::app.table-region label="Responsive items table example">
        <x-tg-ui::app.items-table :rows="$sampleItems" :columns="$sampleItemColumns" />
    </x-tg-ui::app.table-region>
    <div class="app-content" id="compact-nonwrapping-tables">
        <h4>For consideration: compact, non-wrapping tables</h4>
        <p>Jeff liked this pattern while refining Relocation on October 14, 2026. It is implemented in the singular Relocation Material and Review tables and is a candidate for reuse, not a change to every table or the wrapping convention above. When asked for this pattern, use the following details together.</p>
        <ul>
            <li>Keep all column titles, group subheaders, item names and values on one line. Apply <code>white-space: nowrap</code> to the table's <code>th</code> and <code>td</code> through a table class; individual cells do not need inline styles. Keep the table inside the shared table-panel component so narrow screens scroll horizontally rather than wrap, clip or shrink the text.</li>
            <li>Let the Item column take the remaining space without assigning it a width. Use compact percentage widths for the other columns. Percentages are layout targets; the browser may expand columns to keep content on one line.</li>
            <li>For editable requested material, use columns in this order: delete, Item, Requested, Fulfilled, Received. Set the delete column to 1% and each quantity column to 5%, preferably with a <code>colgroup</code>. Quantity inputs are about 10 characters wide (<code>10ch</code>), not stretched to fill the row. Fulfilled and Received are disabled at the request stage and are skipped when tabbing.</li>
            <li>The delete action is a small bold red ✕ in the first column, with an item-specific accessible label. Category : Collection subheaders reserve an empty first cell for that column and span the remaining four columns. Item names beneath them use the existing grouped-item indentation; do not display the SKU beside the name.</li>
            <li>For the read-only Review table, use Item, a three-column Source group, Requested, and a three-column Destination group. Each location's actual name is a centered heading spanning its three columns; omit “stock.” Requested is also centered. Each projection group has current quantity right-aligned, → centered, and projected quantity right-aligned. Target 7% for each numeric projection column, 2% for each arrow column, and 8% for Requested; tighten only horizontal projection padding so the values stay together. Group subheaders span all eight columns.</li>
            <li>Source projection is current minus requested; destination projection is current plus requested. These are hypothetical previews and do not reserve or move inventory. Format numbers with thousands separators. Negative values retain the minus sign and use the shared danger red. Invalid requested quantities highlight the affected row using the error message's text/background colors.</li>
            <li>Use shared table-panel header/footer slots for headings and associated actions. Preserve Display Density for vertical row spacing, input padding and panel padding; compact column widths and horizontal spacing do not require smaller text or fixed row heights.</li>
        </ul>
        <p>Implementation references: <code>resources/views/relocation/material-table.blade.php</code> defines the shared Material/Fulfillment table; <code>resources/views/relocation/work.blade.php</code> defines the Review table; <code>resources/css/workflow/tables.css</code> and <code>resources/css/relocation.css</code> own shared table rules and domain widths; <code>resources/js/relocation.js</code> controls editability, grouped rows and projections. These are in the application checkout. This proposal includes the small row delete action as a specific exception to the general table-action convention above.</p>
    </div>
</section>
<x-tg-ui::app.guide-divider />
<section id="columns" aria-labelledby="columns-title">
    <h2 id="columns-title">Responsive columns</h2>
    <p>A panel can arrange related information in two or more columns when there is room, then stack them as its available width narrows. The toggle changes only this example.</p>
    <p><strong>Standard: columns.</strong> Use <code>app-columns</code> for related groups. Each direct child stays together when stacked, in source order. Default minimum width is 20rem; use <code>app-columns-small</code> for 16rem or <code>app-columns-wide</code> for 22rem. Use <code>app-columns-two</code> for two columns above 64rem, one below; <code>app-columns-three</code> for three/two/one columns at 64rem and 40rem. <code>app-columns-fields</code> fills field widths; <code>app-columns-trim</code> removes outer label margins within grouped columns. Keep related fields inside one child rather than interleaving them.</p>
    <p><strong>Standard: flowing fields.</strong> Use <code>app-field-flow</code> for content-sized label/control units that wrap and align along their bottoms, such as Purchase charges and Relocation tracking. Each direct label contains its own control. Use <code>app-field-flow-separated</code> when repeating rows need a trailing field gap. Domain styles may set specific field widths, but must not duplicate the wrapping layout.</p>
    <p>Both foundations live in <code>resources/css/layouts.css</code>, use the viewer’s density for vertical gaps, and share a 2rem column gap or 1rem flowing-field gap. Preserve reading order and grouped sections when choosing a variant.</p>
    <div class="app-actions"><x-tg-ui::app.action type="button" data-guide-width-toggle aria-controls="guide-column-panel" aria-pressed="false">Show narrow panel</x-tg-ui::app.action></div>
    <div class="app-content" id="guide-column-panel">
        <div class="app-columns app-columns-small">
            <section><h3>Collection</h3><p>Pronoun ribbons</p><p>Category: Ribbon</p><a href="#table-panel">View the sample table</a></section>
            <section><h3>Inventory</h3><p>370 available</p><p>300 at Central</p><p>Review quantities before requesting a relocation.</p></section>
        </div>
    </div>
</section>
<x-tg-ui::app.guide-divider />
<section class="app-content"><h2>Read-only labeled values</h2><p>Use <code>x-tg-ui::app.detail-list</code> for labeled values. Labels are semibold (600); values inherit normal body typography. The shared <code>resources/css/details.css</code> owns density-based row gaps, multiline values, long-text wrapping and stacking below 48rem. Default/content labels fit within 45% of the list; <code>variant="fixed"</code> uses 11rem labels, <code>"compact"</code> uses 6rem and <code>"stacked"</code> always places values below labels. Keep each label/value pair in source order. Do not add domain-specific typography rules.</p><x-tg-ui::app.detail-list><dt>Label</dt><dd>Normal body text</dd><dt>Mailing address</dt><dd>Recipient name
Street address
Locality and postal details</dd></x-tg-ui::app.detail-list></section>
<x-tg-ui::app.guide-divider />
<section class="app-panel-stack" id="statuses" aria-labelledby="statuses-title">
    <h2 id="statuses-title">Status indicators</h2>
    <div class="app-content">
        <p>Status badges combine a short text label with a color. Use the established workflow states; color supplements the label and never replaces it.</p>
        <div class="app-inline-group">@foreach(array_map('ucfirst', array_keys(config('tg-ui.status-badges.statuses'))) as $status)<x-tg-ui::app.status-badge :status="$status" />@endforeach</div>
        <p>The central color and label mappings are <code>config/status-badges.php</code>. All badges use <code>x-tg-ui::app.status-badge</code>; client updates use <code>updateStatusBadge</code> from <code>resources/js/status-badges.js</code>, reading the same mappings supplied by the shell. Purchase's stored Request displays as Requested; Draft stays Draft. An optional label overrides the mapped wording without changing the underlying status (for example, a corrected final report). Unknown statuses retain their text and the configured pending color fallback.</p>
        <label>Preview status<select data-guide-status-choice>@foreach(array_keys(config('tg-ui.status-badges.statuses')) as $status)<option value="{{ ucfirst($status) }}">{{ ucfirst($status) }}</option>@endforeach</select></label>
        <x-tg-ui::app.status-badge status="New" data-guide-status-preview />
        <p>Place status beside a record title and in a dedicated table column. A workflow's editing step does not create a new business status.</p>
        <div class="app-title-row"><h3>Sample collection</h3><x-tg-ui::app.status-badge status="Active" /></div>
    </div>
    <x-tg-ui::app.table-region label="Status column example"><table><thead><tr><th>Collection</th><th>Status</th></tr></thead><tbody><tr><td>Pronoun ribbons</td><td><x-tg-ui::app.status-badge status="Active" /></td></tr><tr><td>Retired ribbons</td><td><x-tg-ui::app.status-badge status="Archived" /></td></tr></tbody></table></x-tg-ui::app.table-region>
</section>
@endsection
