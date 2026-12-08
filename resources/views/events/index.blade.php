@extends('layouts.app')

@section('title', 'Browse events')
@section('description', 'Upcoming regional expos, technical summits and training workshops of the Global Trade Association. See dates, venues, prices and seats left.')

@php
    $activeChapter = $chapters->firstWhere('id', request()->integer('chapter'));
    $chips = array_filter([
        'q' => request('q') ? '“'.request('q').'”' : null,
        'type' => $activeType ? \App\Models\Event::TYPES[$activeType] : null,
        'chapter' => $activeChapter?->name,
        'when' => $activeWindow ? \App\Http\Controllers\EventBrowseController::WINDOWS[$activeWindow][0] : null,
        'open' => $onlyOpen ? 'Open for registration' : null,
    ]);
@endphp

@section('content')
    <div class="page-head feed-head">
        <div>
            <div class="eyebrow">Event catalog</div>
            <h1>Expos, summits and workshops</h1>
            <p class="feed-lead">
                <strong>{{ number_format($upcomingCount) }}</strong> upcoming {{ Str::plural('event', $upcomingCount) }} across {{ $chapters->count() }} regional chapters,
                <strong>{{ number_format($openCount) }}</strong> open for registration now.
            </p>
        </div>
    </div>

    <div class="feed-layout">
        <div class="feed-main">
            @if ($spotlight)
                @include('partials.event-spotlight', ['event' => $spotlight])
            @endif

            {{-- One bar under the flagship event and above the cards: search and "when" are always in view; type, chapter and "open now" fold behind Show filters. --}}
            <form class="toolbar feed-toolbar" method="GET" action="{{ route('events.index') }}" id="feed-filter-form" data-clean-query aria-label="Filter events">
                <div class="toolbar-search">
                    @include('partials.icon', ['name' => 'search'])
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search title, city or venue" aria-label="Search events">
                </div>

                <div class="pill-set toolbar-quick" role="group" aria-label="When">
                    <label class="pill"><input type="radio" name="when" value="" @checked(! $activeWindow) data-autosubmit><span>Any time</span></label>
                    @foreach (\App\Http\Controllers\EventBrowseController::WINDOWS as $value => [$label])
                        @continue($value === 'past' && ! $historyEnabled)
                        <label class="pill"><input type="radio" name="when" value="{{ $value }}" @checked($activeWindow === $value) data-autosubmit><span>{{ $label }}</span></label>
                    @endforeach
                </div>

                @php $moreActive = count(array_filter([$activeType, $activeChapter, $onlyOpen])); @endphp
                @component('partials.filter-more', ['active' => $moreActive, 'remember' => 'feed-filters'])
                    <div class="toolbar-field">
                        <span class="toolbar-label">Type</span>
                        <div class="pill-set" role="group" aria-label="Type">
                            <label class="pill"><input type="radio" name="type" value="" @checked(! $activeType) data-autosubmit><span>All types</span></label>
                            @foreach (\App\Models\Event::TYPES as $value => $label)
                                <label class="pill"><input type="radio" name="type" value="{{ $value }}" @checked($activeType === $value) data-autosubmit><span>{{ $label }} <em>{{ $typeCounts[$value] ?? 0 }}</em></span></label>
                            @endforeach
                        </div>
                    </div>

                    <label class="toolbar-field">
                        <span class="toolbar-label">Chapter</span>
                        <select name="chapter" data-autosubmit>
                            <option value="">All chapters ({{ $upcomingCount }})</option>
                            @foreach ($chapters as $chapter)
                                <option value="{{ $chapter->id }}" @selected($activeChapter?->id === $chapter->id)>{{ $chapter->name }} ({{ $chapterCounts[$chapter->id] ?? 0 }})</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="switch">
                        <input type="checkbox" name="open" value="1" @checked($onlyOpen) data-autosubmit>
                        <span class="switch-track" aria-hidden="true"></span>
                        <span>Only events I can register for now</span>
                    </label>

                    <div class="toolbar-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Apply</button>
                        @if (count($chips))
                            <a class="btn btn-ghost btn-sm" href="{{ route('events.index') }}">Clear all</a>
                        @endif
                    </div>
                @endcomponent
            </form>

            <div class="feed-bar" role="status">
                <span class="feed-bar-count">
                    @if ($events->total())
                        Showing {{ $events->firstItem() }}–{{ $events->lastItem() }} of {{ $events->total() }}
                    @else
                        No events found
                    @endif
                </span>
                @foreach ($chips as $key => $label)
                    <a class="feed-chip" href="{{ request()->fullUrlWithoutQuery([$key, 'page']) }}" aria-label="Remove filter: {{ $label }}">{{ $label }}<span aria-hidden="true">@include('partials.icon', ['name' => 'close'])</span></a>
                @endforeach
            </div>

            @if ($events->isEmpty())
                <div class="empty">
                    @include('partials.icon', ['name' => 'calendar', 'class' => 'icon-lg'])
                    No upcoming events match those filters.
                    @if (count($chips))<br><a href="{{ route('events.index') }}">Show all events</a>@endif
                </div>
            @else
                @foreach ($events->getCollection()->groupBy(fn ($event) => $event->starts_at->format('F Y')) as $month => $monthEvents)
                    <section class="feed-month" aria-labelledby="month-{{ $loop->index }}">
                        <h2 class="feed-month-title" id="month-{{ $loop->index }}">
                            {{ $month }}
                            <span>{{ $monthEvents->count() }} {{ Str::plural('event', $monthEvents->count()) }}</span>
                        </h2>
                        <ol class="ticket-grid">
                            @foreach ($monthEvents as $event)
                                @include('partials.event-card', [
                                    'event' => $event,
                                    'connection' => $connections[$event->id] ?? null,
                                    'eager' => $loop->parent->first && $loop->index < 3,
                                ])
                            @endforeach
                        </ol>
                    </section>
                @endforeach
                {{ $events->links() }}
            @endif
        </div>
    </div>
@endsection
