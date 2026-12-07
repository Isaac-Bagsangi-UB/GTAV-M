{{--
    The folding half of a filter bar (form.toolbar): a "Show filters / Hide filters" button, and the filters it reveals on their own row.
    The search box and any quick choices stay outside it, so they are always in view.
    It starts folded unless one of its filters is in use; on wide screens it opens again as the person last left it.
    $inline: for a short bar (one or two dropdowns): on tablets and wider the button is not needed, so the filters sit beside the search
    (open there, folded on phones unless in use).
    Use: @component('partials.filter-more', ['active' => 1, 'remember' => 'key', 'inline' => false]) ...filters... @endcomponent
--}}
@php
    $active ??= 0;
    $remember ??= null;
    $inline ??= false;
@endphp
<details @class(['toolbar-more', 'is-inline' => $inline]) @if ($active || $inline) open @endif
    @if ($active) data-active @elseif ($inline) data-collapse-below="768" @endif
    @if ($remember && ! $inline) data-remember="{{ $remember }}" @endif>
    <summary class="toolbar-toggle">
        @include('partials.icon', ['name' => 'filter'])
        <span class="toolbar-toggle-show">Show filters</span>
        <span class="toolbar-toggle-hide">Hide filters</span>
        @if ($active)<span class="toolbar-count" aria-label="{{ $active }} in use">{{ $active }}</span>@endif
    </summary>
    <div class="toolbar-more-body">
        {{ $slot }}
    </div>
</details>
