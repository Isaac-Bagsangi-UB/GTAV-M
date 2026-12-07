@if ($paginator->hasPages())
    <nav class="pager" aria-label="Pagination">
        @if ($paginator->onFirstPage())
            <span class="disabled">@include('partials.icon', ['name' => 'prev'])Previous</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev">@include('partials.icon', ['name' => 'prev'])Previous</a>
        @endif

        <span>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>

        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next">Next @include('partials.icon', ['name' => 'next'])</a>
        @else
            <span class="disabled">Next @include('partials.icon', ['name' => 'next'])</span>
        @endif
    </nav>
@endif
