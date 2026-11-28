@php
    $pages = [
        'index' => 'Overview',
        'presentation' => 'Presentation',
        'forms' => 'Forms',
        'notifications' => 'Notifications',
        'workflow' => 'Workflow',
        'tabbed-form' => 'Tabbed form',
        'table-sections' => 'Table sections',
        'print' => 'Print',
    ];
    $navigation = [];
    foreach ($pages as $page => $label) {
        $name = 'tg-ui.guide.'.$page;
        $navigation[] = ['href' => route($name), 'label' => $label, 'current' => request()->routeIs($name)];
    }
@endphp
<x-tg-ui::app.shell :title="trim($__env->yieldContent('title'))" app-name="TG UI Style Guide" :navigation="$navigation">
    <x-slot:head>
        <link rel="stylesheet" href="{{ asset('vendor/tg-ui/guide.css') }}">
        <script type="module" src="{{ asset('vendor/tg-ui/guide.js') }}"></script>
    </x-slot:head>
    <x-slot:headerActions>
        <label>Display density
            <select data-density-preview>
                <option value="compact">Compact</option>
                <option value="standard" selected>Standard</option>
                <option value="spacious">Spacious</option>
            </select>
        </label>
    </x-slot:headerActions>
    <div class="app-panel-stack">
        <div class="app-content">
            <h1>@yield('title')</h1>
            <p>@yield('intro') Examples use fictional data.</p>
        </div>
        @yield('guide-content')
    </div>
</x-tg-ui::app.shell>
