{{--
    Breadcrumb trail for pages two or more levels deep, with a Back button to the page one level up.
    Usage: @include('partials.breadcrumbs', ['trail' => ['Events' => route('manage.events.index'), $event->title => null]])
    The last entry (url null) is the current page. The Back button goes to the last entry that has a url.
--}}
@php
    $parentLabel = collect($trail)->filter()->keys()->last();
    $parentUrl = $parentLabel !== null ? $trail[$parentLabel] : null;
@endphp
<nav class="breadcrumbs" aria-label="Breadcrumb">
    @if ($parentUrl)
        <a class="back-link" href="{{ $parentUrl }}">
            @include('partials.icon', ['name' => 'back'])
            <span>Back<span class="sr-only"> to {{ $parentLabel }}</span></span>
        </a>
    @endif
    <ol>
        @foreach ($trail as $label => $url)
            @if ($url)
                <li><a href="{{ $url }}">{{ $label }}</a></li>
            @else
                <li><span aria-current="page">{{ \Illuminate\Support\Str::limit($label, 48) }}</span></li>
            @endif
        @endforeach
    </ol>
</nav>
