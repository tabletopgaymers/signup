@extends('tg-ui::guide.layout')
@section('title', 'Workflow components')
@section('intro', 'Shared components for step-by-step work. These examples do not save data.')
@section('guide-content')
<div class="app-content">
    <h2>In-page tabs</h2>
    <p>Use x-tg-ui::workflow.tabs with a unique prefix, labels, initial active key and accessible label. Pair each key with x-tg-ui::workflow.tab-panel. The same page remains loaded; the URL remembers the selected section.</p>
    <p>Left/Right arrows, Home and End select and focus tabs; Tab keeps its normal behavior. The shared tab strip has no enclosing panel, rests on a baseline and scrolls horizontally on narrow screens without wrapping. Both in-page tabs and linked steps use this styling; keep their distinct navigation semantics. Content panels use the caller's padding class. The shared heading places its title and actions on one row, wrapping on small screens.</p>
</div>
@foreach(['tab'=>'Primary specimen','second-tab'=>'Independent specimen'] as $parameter=>$specimen)
@php($active = in_array(request($parameter), ['basic','material','review']) ? request($parameter) : 'basic')
<div class="app-panel-stack" data-workflow-demo="{{ $parameter }}">
    <x-tg-ui::workflow.tabs :prefix="$parameter" :label="$specimen" :active="$active" :tabs="['basic'=>'Basic info','material'=>'Material','review'=>'Review']" />
    @foreach(['basic'=>'Basic info','material'=>'Material','review'=>'Review'] as $key=>$title)
    <x-tg-ui::workflow.tab-panel class="app-content" :id="$parameter.'-panel-'.$key" :labelledby="$parameter.'-tab-'.$key" :active="$active === $key">
        <x-tg-ui::workflow.heading><h2>{{ $specimen }}: {{ $title }}</h2><x-tg-ui::app.action type="button" :disabled="true">Sample action</x-tg-ui::app.action></x-tg-ui::workflow.heading>
        <p>This is {{ $title }}. Its disabled action demonstrates caller-controlled availability.</p>
    </x-tg-ui::workflow.tab-panel>
    @endforeach
</div>
@endforeach
<div class="app-content"><h2>Heading and action rows</h2><p>Use <code>x-tg-ui::app.heading-row</code> with <code>variant="page"</code>, <code>"section"</code> or <code>"table"</code>. One foundation owns alignment and wrapping in <code>resources/css/headings.css</code>. Page rows preserve H1/status and the top-level action grid; section rows preserve density-based trailing spacing; table rows support flexible description/footer copy. Existing <code>x-tg-ui::app.page-heading</code> and <code>x-tg-ui::workflow.heading</code> delegate to this foundation. Keep domain titles, actions and permissions in callers. These internal row gaps are separate from the density-based gap between panels.</p></div>
<div class="app-content"><h2>Linked steps</h2><p>Use x-tg-ui::workflow.steps for pages that navigate to server routes. Supply ordinary links and aria-current="page" on the current one. They share tab styling but retain link semantics and native keyboard behavior.</p></div>
<x-tg-ui::workflow.steps label="Linked step specimen">
    <x-tg-ui::app.action  :href="route('tg-ui.guide.workflow')" aria-current="page">Workflow components</x-tg-ui::app.action>
    <x-tg-ui::app.action  :href="route('tg-ui.guide.forms')">Forms</x-tg-ui::app.action>
</x-tg-ui::workflow.steps>
<div class="app-content"><h2>Agent usage</h2><p>Import <code>mountTabs</code> from <code>packages/tg-ui/resources/js/workflow/tabs.js</code> in the host page entry. Pass the form/root, initialKey and an onChange callback for domain refreshes. Use queryParam when independent widgets share a page. activate(key) supports Next and error links; destroy() removes listeners. Repeated mounting returns the existing instance. Never use tab styling to infer permission, persistence or validation rules.</p></div>
<div class="app-content"><h2>Asset ownership</h2><p>The shell loads the published <code>vendor/tg-ui/app.css</code> and <code>vendor/tg-ui/app.js</code> files. These are built into the package. Use your host build for page-specific code and import only the shared modules your page needs. Initialize modules that use the shell after the published entry has run.</p><p>For programmatic tab changes immediately after a save, <code>activate(key, {allowDisabled: true})</code> can bypass temporarily disabled buttons when the caller has already authorized the transition. Keep the workflow checks and save state in the host app.</p></div>
<div class="app-content">
    <h2>Tables and quantity navigation</h2>
    <p>x-tg-ui::app.table-region retains its header/content/footer slots and adds opt-in nowrap, quantity-fields, separators and numeric (all or after-first) options. Other callers retain their existing defaults. Standard density and grouped-item indentation come from the app theme.</p>
    <p>Use table-action-column (1%), table-quantity-column (5%), table-numeric, table-heading-center and table-border-left/right on caller-defined columns/cells. A variance sub-column uses table-variance table-joined to keep its separator inside the group invisible. table-row-error shares the error notification colors. Domain-specific widths remain caller choices.</p>
    <p>In editable quantity fields only, Enter/Down moves to the next editable visible field, Up moves back, and the value is selected. Read-only/disabled/hidden fields are skipped; no wrapping or submit occurs at the ends. Tab, modified keys and other fields retain native behavior.</p>
    <p>Import mountQuantityNavigation from resources/js/workflow/quantity-navigation.js. Supply root, resolveFields(input) returning the current intended column/group, and optional isBusy(). The module never parses values or sets editability. Delegation finds new rows at keydown time; repeated mounting returns the existing instance and destroy() removes its listener.</p>
</div>
<form class="app-panel-stack" data-quantity-demo>
<x-tg-ui::app.table-region label="Quantity navigation specimen" :nowrap="true" :quantity-fields="true" :separators="true" numeric="after-first">
    <x-slot:header><x-tg-ui::workflow.heading><h2>Quantity specimen</h2><x-tg-ui::app.action type="button" data-demo-add-row>Add sample row</x-tg-ui::app.action></x-tg-ui::workflow.heading></x-slot:header>
    <table><colgroup><col><col class="table-quantity-column"><col class="table-quantity-column"><col class="table-action-column"></colgroup>
        <thead><tr><th>Item</th><th class="table-heading-center">Requested</th><th class="table-heading-center" colspan="2">Fulfilled</th></tr></thead>
        <tbody>
            <tr class="group-row"><th colspan="4">Sample category : Sample collection</th></tr>
            <tr><td class="app-grouped-item">First item</td><td><input data-demo-quantity aria-label="First quantity" value="10"></td><td class="table-variance table-joined"><span class="table-variance-negative">[ - 2 ]</span></td><td>8</td></tr>
            <tr><td class="app-grouped-item">Read-only item</td><td><input data-demo-quantity aria-label="Read-only quantity" value="20" readonly></td><td class="table-variance table-joined"></td><td>20</td></tr>
            <tr><td class="app-grouped-item">Disabled item</td><td><input data-demo-quantity aria-label="Disabled quantity" value="30" disabled></td><td class="table-variance table-joined"></td><td>30</td></tr>
            <tr hidden><td class="app-grouped-item">Hidden item</td><td><input data-demo-quantity aria-label="Hidden quantity" value="40"></td><td></td><td></td></tr>
            <tr class="table-row-error"><td class="app-grouped-item">Last editable item (error specimen)</td><td><input data-demo-quantity aria-label="Last quantity" value=""></td><td class="table-variance table-joined"></td><td>0</td></tr>
        </tbody>
    </table>
    <x-slot:footer><p>Nothing saves. Add a row to demonstrate navigation finding new fields without remounting.</p></x-slot:footer>
</x-tg-ui::app.table-region>
<fieldset disabled><label>Disabled fieldset specimen<input data-demo-quantity value="50"></label></fieldset>
<template><tr data-demo-dynamic><td class="app-grouped-item"></td><td><input data-demo-quantity></td><td class="table-variance table-joined"></td><td>0</td></tr></template>
</form>
<div class="app-content">
    <h2>Unsaved changes</h2>
    <p>Type in this field, then follow any normal site link. The shared shell opens one confirmation modal; Keep editing or Escape preserves the field and restores focus. Leave without saving navigates once. Browser reload/close uses the native browser warning. Reset demo clears its dirty state. Nothing is saved.</p>
    <form data-unsaved-demo><label>Unsaved demo text<input></label><x-tg-ui::app.action type="reset">Reset demo</x-tg-ui::app.action> <a href="{{ route('tg-ui.guide.forms') }}">Leave for Forms</a></form>
    <p>Import <code>mountUnsavedChanges</code> from <code>packages/tg-ui/resources/js/workflow/unsaved-changes.js</code>; supply root, isDirty(), optional isBusy() and message. The application shell is required. The caller owns dirty state and clears only its successfully saved section. confirm(callback, options) uses the shell modal for deliberate actions; allowDeparture() suppresses the unload warning for an accepted server submission; isLeaving() prevents recursive confirmations, and destroy() unregisters listeners/guard. Optional text/title/actionLabel/origin retain the caller's action wording and focus target.</p>
    <p>The shell's optional guard.onLeave callback prevents a second native warning after an approved link departure. Existing guards without it retain their behavior. Field qualifiers, error/notice styling and Ctrl/Cmd+S continue using the existing shared shell/shortcut assets; domain validation messages and save responses remain caller-owned.</p>
</div>
<div class="app-content">
    <h2>Standalone print documents</h2>
    <p><a href="{{ route('tg-ui.guide.print') }}" target="_blank" rel="noopener">Open printable specimen</a>. This uses the real x-tg-ui::print.layout and x-tg-ui::print.header, including an empty Notes box and enough fictional rows to inspect pagination.</p>
    <p><code>x-tg-ui::print.layout</code> supplies a centered 65rem page, a title and a Print button. It loads the published <code>vendor/tg-ui/print.css</code> and <code>vendor/tg-ui/print.js</code>. Use its content slot for the document and pass an optional <code>styles</code> array of resolved stylesheet URLs. For a host Vite stylesheet, pass <code>Vite::asset('resources/css/worksheet.css')</code>, with that file configured as a host entry. <code>x-tg-ui::print.header</code> accepts an ordered label/value map, notes and an optional <code>notes-label</code>.</p>
    <p>Both application pages and standalone documents use the shared print-table foundation: 11pt text, collapsed black 1pt cell borders, compact padding and half-inch page margins. Put column labels in one thead so they repeat on each page. Collection labels are ordinary body rows; keep each with its first item, but let collections flow across pages. Use print-material, print-group-row, print-item, print-quantity-column, print-quantity and print-quantity-heading for standalone worksheets. Widths, labels, data and empty-state rows remain caller-owned. app-screen-only and print-screen-only hide controls or instructions when printing; ordinary pages do not need a separate print table.</p>
    <p>Shared print-table styling lives in <code>resources/css/print-tables.css</code>, imported by the application and standalone print entries. It uses this specimen's compact spacing, 11pt table type with 0.25em vertical and 0.5em horizontal cell padding, 1pt black borders and grey collection headings. Header repetition and row break protection share the same owner. Document paper sizes, column widths and space for handwriting remain document-specific.</p>
    <p>The Print button opens the browser print dialog. If your workflow needs to save data before opening a printable view, handle that in the host app.</p>
</div>
<x-tg-ui::app.guide-divider />
<x-tg-ui::app.panel-stack>
    <div class="app-content"><h2>Panel composition</h2><p>Use x-tg-ui::app.panel-stack to give sections one consistent density-based section gap (10px Compact, 12px Standard, 14px Spacious), including across form boundaries. The shared --app-section-gap token owns this spacing; it follows Display Density. Apply app-panel-stack to existing forms or unpadded tab sections rather than nesting forms. The common page layout already stacks top-level content sections. Add a stack inside forms or tab sections that contain multiple panels. Stack children surrender their outer margins; hidden sections consume no gap.</p><p>For one collapsible section, use x-tg-ui::app.collapsible-panel with a title and body slot. The details element is the panel; do not wrap it in app-content. It preserves native summary and open behavior, with shared density padding.</p></div>
    <x-tg-ui::app.collapsible-panel title="Collapsible specimen"><p>One border surrounds the summary and this body.</p></x-tg-ui::app.collapsible-panel>
</x-tg-ui::app.panel-stack>
@endsection
