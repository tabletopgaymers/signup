@extends('tg-ui::guide.layout')
@section('title', 'Style Guide')
@section('intro', 'Shared visual standards and interactive examples for TG Laravel projects.')
@section('guide-content')
<div class="app-content">
    <h2>Start with shared components</h2>
    <p>Use the same tokens for color, typography, spacing and density. Build pages from the shared layout, fields, actions and tables. Keep validation, permissions and business actions in the host app.</p>
    <ul>
        <li><a href="{{ route('tg-ui.guide.presentation') }}">Presentation</a> covers density, panels, tables, status and layout.</li>
        <li><a href="{{ route('tg-ui.guide.forms') }}">Forms</a> covers field labels, errors and action states.</li>
        <li><a href="{{ route('tg-ui.guide.notifications') }}">Notifications</a> covers notices and confirmation.</li>
        <li><a href="{{ route('tg-ui.guide.workflow') }}">Workflow</a> and <a href="{{ route('tg-ui.guide.tabbed-form') }}">Tabbed form</a> show working controls.</li>
        <li><a href="{{ route('tg-ui.guide.table-sections') }}">Table sections</a> and <a href="{{ route('tg-ui.guide.print') }}">Print</a> show document and table layout.</li>
    </ul>
</div>
@endsection
