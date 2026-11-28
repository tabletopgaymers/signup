{{-- Page through a Laravel paginator using TG UI action links and plain-language page counts. --}}
@props(['paginator'])
@if ($paginator->hasPages())
    <nav class="app-actions" aria-label="Pagination">
        @if ($paginator->previousPageUrl())
            <x-tg-ui::app.action :href="$paginator->previousPageUrl()" size="small" rel="prev">Previous</x-tg-ui::app.action>
        @endif
        <span>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>
        @if ($paginator->nextPageUrl())
            <x-tg-ui::app.action :href="$paginator->nextPageUrl()" size="small" rel="next">Next</x-tg-ui::app.action>
        @endif
    </nav>
@endif
