@extends('layouts.app')

@section('title', 'My sessions')
@section('noindex', '1')

@php
    $me = auth()->user();
    $headings = ['upcoming' => 'Upcoming sessions', 'past' => 'Past sessions', 'all' => 'All sessions'];
    $groupTitles = ['upcoming' => 'Coming up', 'past' => 'Past sessions'];
    $empty = ['upcoming' => 'No other upcoming sessions.', 'past' => 'You have no past sessions yet.'];
    // "Dr. Helena Vos" is greeted as Helena: titles such as Dr. or Ms. are skipped.
    $firstName = collect(explode(' ', $me->name))->first(fn ($word) => ! str_ends_with($word, '.')) ?? $me->name;
    // The banner shows a different venue from the featured session below it when there is one.
    $heroEvent = $schedule->get(1) ?? $next;
    $narrowed = $filters['type'] || $filters['region'] || $filters['q'] !== '';

    // Every pill and tile is a plain link that changes one filter and keeps the others ("upcoming" is the default, so it is left out).
    $link = function (array $change) use ($filters): string {
        $query = array_merge($filters, $change);
        if ($query['show'] === 'upcoming') {
            $query['show'] = null;
        }

        return route('speaker.sessions', array_filter($query, fn ($value) => $value !== null && $value !== ''));
    };
    // The tiles count what the filters leave, so they always agree with the cards below.
    $tiles = [
        'all' => ['Total sessions', $counts['all'], 'chart'],
        'upcoming' => ['Upcoming', $counts['upcoming'], 'calendar'],
        'past' => ['Past', $counts['past'], 'clock'],
    ];
@endphp

@section('content')
    @if ($errors->any())
        <div class="flash flash-error" role="alert">{{ $errors->first() }}</div>
    @endif

    {{-- Welcome banner with the next session's venue, and the counts beside it (each count opens that list). --}}
    <div class="ss-top">
        <section class="ss-hero">
            <div class="ss-hero-text">
                <p class="eyebrow">Welcome back, {{ $firstName }}</p>
                @if ($next)
                    <h1>Your next session <span>awaits</span></h1>
                @else
                    <h1>Your speaking <span>sessions</span></h1>
                @endif
                <p class="ss-hero-lead">Share what you know, hand out your slides and collect your certificate, all in one place.</p>
                <a class="btn btn-primary btn-sm" href="{{ route('events.index') }}">Browse events @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            @if ($heroEvent)
                <div class="ss-hero-photo">
                    @include('partials.event-cover', ['event' => $heroEvent, 'variant' => 'feature', 'eager' => true])
                </div>
            @endif
        </section>

        <nav class="ss-stats" aria-label="Show">
            @foreach ($tiles as $key => [$label, $value, $icon])
                <a @class(['ss-stat', 'is-active' => $filters['show'] === $key]) href="{{ $link(['show' => $key]) }}" @if ($filters['show'] === $key) aria-current="true" @endif>
                    <span class="ss-stat-icon">@include('partials.icon', ['name' => $icon])</span>
                    <strong>{{ $value }}</strong>
                    <span class="ss-stat-label">{{ $label }}</span>
                    <span class="ss-stat-detail">{{ $details[$key] }}</span>
                </a>
            @endforeach
        </nav>
    </div>

    {{-- Section head, then one filter bar: search, type and region dropdowns (each applies as soon as it changes). --}}
    <div class="ss-head">
        <h2>@include('partials.icon', ['name' => 'calendar']){{ $headings[$filters['show']] }}
            <small>{{ $counts[$filters['show']] }}{{ $narrowed ? ' matching' : '' }}</small></h2>
    </div>
    <form class="ss-filters" method="GET" action="{{ route('speaker.sessions') }}" role="search" aria-label="Filter my sessions" data-clean-query>
        @if ($filters['show'] !== 'upcoming')
            <input type="hidden" name="show" value="{{ $filters['show'] }}">
        @endif
        <label class="ss-filter-search">
            @include('partials.icon', ['name' => 'search'])
            <span class="sr-only">Search my sessions</span>
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search event, city or topic">
        </label>
        <label class="ss-filter-select">
            <span class="ss-filter-label">@include('partials.icon', ['name' => 'filter'])Type</span>
            <select name="type" data-autosubmit>
                <option value="">All types</option>
                @foreach ($types as $value => $label)
                    <option value="{{ $value }}" @selected($filters['type'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="ss-filter-select">
            <span class="ss-filter-label">@include('partials.icon', ['name' => 'globe'])Region</span>
            <select name="region" data-autosubmit>
                <option value="">All regions</option>
                @foreach ($regions as $code => $name)
                    <option value="{{ $code }}" @selected($filters['region'] === $code)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn btn-sm btn-primary ss-filter-go" type="submit">Search</button>
        @if ($narrowed)
            <a class="ss-filter-clear" href="{{ $link(['type' => null, 'region' => null, 'q' => null]) }}">@include('partials.icon', ['name' => 'close'])Clear filters</a>
        @endif
    </form>

    {{-- The next session, as a wide banner. --}}
    @if ($featured)
        @php
            $place = $featured->venue.($featured->city ? ', '.$featured->city : '');
        @endphp
        <article class="ss-featured">
            <div class="ss-featured-text">
                <span class="ss-badge">@include('partials.icon', ['name' => 'star'])Next up</span>
                <h3><a href="{{ route('events.show', $featured) }}">{{ $featured->title }}</a></h3>
                <ul class="ss-featured-meta">
                    <li>@include('partials.icon', ['name' => 'calendar']){{ $featured->dateRange() }}</li>
                    <li>@include('partials.icon', ['name' => 'pin']){{ $place }}</li>
                    <li>@include('partials.icon', ['name' => 'users']){{ number_format($featured->confirmed_registrations_count) }} of {{ number_format($featured->capacity) }} registered</li>
                </ul>
                @if ($featured->pivot->topic)
                    <p class="ss-featured-topic">@include('partials.icon', ['name' => 'mic'])Your talk: {{ $featured->pivot->topic }}</p>
                @endif
                <div class="ss-featured-actions">
                    <a class="btn btn-sm" href="{{ route('events.show', $featured) }}">View details @include('partials.icon', ['name' => 'arrow'])</a>
                    <a class="link-icon" href="{{ route('events.show', $featured) }}#materials">@include('partials.icon', ['name' => 'file'])Materials ({{ $featured->materials->count() }})</a>
                </div>
            </div>
            <a class="ss-featured-photo" href="{{ route('events.show', $featured) }}" tabindex="-1" aria-hidden="true">
                @include('partials.event-cover', ['event' => $featured, 'variant' => 'feature'])
            </a>
        </article>
    @endif

    <div class="ss-body">
        <div class="ss-main">
            @foreach ($groups as $key => $sessions)
                @if ($filters['show'] === 'all' && $sessions->isEmpty())
                    @continue
                @endif
                <section class="feed-month" aria-labelledby="sessions-{{ $key }}">
                    @if ($filters['show'] === 'all' || $key === 'upcoming')
                        <h2 class="feed-month-title" id="sessions-{{ $key }}">
                            {{ $key === 'upcoming' && $featured ? 'More coming up' : $groupTitles[$key] }}
                            <span>{{ $sessions->count() }} {{ Str::plural('session', $sessions->count()) }}</span>
                        </h2>
                    @else
                        <h2 class="sr-only" id="sessions-{{ $key }}">{{ $groupTitles[$key] }}</h2>
                    @endif
                    @if ($sessions->isEmpty())
                        <div class="empty">
                            @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
                            {{ $narrowed ? 'No sessions match these filters.' : ($key === 'upcoming' && ! $featured ? 'You have no upcoming sessions.' : $empty[$key]) }}
                        </div>
                    @else
                        <ol class="session-grid">
                            @foreach ($sessions as $session)
                                @include('partials.session-card', ['session' => $session])
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endforeach

            @if ($filters['show'] === 'all' && $counts['all'] === 0)
                <div class="empty">
                    @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
                    {{ $narrowed ? 'No sessions match these filters.' : 'You have not been assigned to any event yet. A chapter manager will add you to a session.' }}
                </div>
            @endif
        </div>

        {{-- The next few sessions in date order, whatever the filters. --}}
        <aside class="ss-schedule" aria-labelledby="schedule-title">
            <div class="ss-schedule-head">
                <h2 id="schedule-title">@include('partials.icon', ['name' => 'calendar'])My schedule</h2>
                <a class="link-icon" href="{{ route('speaker.sessions') }}">See all @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            @if ($schedule->isEmpty())
                <p class="muted small">Nothing scheduled. New sessions show up here as soon as a chapter manager adds you.</p>
            @else
                <ol class="ss-timeline">
                    @foreach ($schedule as $item)
                        <li>
                            <a href="{{ route('events.show', $item) }}">
                                <span class="ss-timeline-thumb">@include('partials.event-cover', ['event' => $item, 'variant' => 'thumb'])</span>
                                <span class="ss-timeline-text">
                                    <span class="ss-timeline-when">{{ $item->starts_at->format('M j') }} · {{ $item->starts_at->format('g:i A') }}</span>
                                    <strong>{{ $item->title }}</strong>
                                    <span class="ss-timeline-where">{{ $item->city ?: $item->venue }}</span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            @endif
        </aside>
    </div>
@endsection
