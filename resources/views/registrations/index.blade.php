@extends('layouts.app')

@section('title', 'My passes')
@section('noindex', '1')

@php
    $headings = ['upcoming' => 'Upcoming', 'past' => 'Past events', 'cancelled' => 'Cancelled'];
    $empty = [
        'upcoming' => 'You have no upcoming events.',
        'past' => 'You have no past events yet.',
        'cancelled' => 'You have no cancelled registrations.',
    ];
    $filtered = $search !== '' || $activeType;
@endphp

@section('content')
    <div class="page-head feed-head">
        <div>
            <div class="eyebrow">{{ auth()->user()->company }}</div>
            <h1>My passes</h1>
            <p class="feed-lead">
                <strong>{{ $counts['upcoming'] }}</strong> upcoming, <strong>{{ $counts['past'] }}</strong> past
                @if ($filtered) matching your search @endif
            </p>
        </div>
        <a class="btn btn-primary btn-sm" href="{{ route('events.index') }}">Register for another event</a>
    </div>

    {{-- Same filter bar as the event feed: search and the group to show are always in view; event type sits beside them. --}}
    <form class="toolbar" method="GET" action="{{ route('registrations.index') }}" data-clean-query aria-label="Filter my passes">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ $search }}" placeholder="Search event, city or reference" aria-label="Search my passes">
        </div>

        <div class="pill-set toolbar-quick" role="group" aria-label="Show">
            @foreach (\App\Http\Controllers\RegistrationController::SHOWS as $value => $label)
                <label class="pill"><input type="radio" name="show" value="{{ $value === 'upcoming' ? '' : $value }}" @checked($show === $value) data-autosubmit><span>{{ $label }} <em>{{ $counts[$value] }}</em></span></label>
            @endforeach
        </div>

        @component('partials.filter-more', ['active' => $activeType ? 1 : 0, 'inline' => true])
            <label class="toolbar-field">
                <span class="toolbar-label">Type</span>
                <select name="type" data-autosubmit>
                    <option value="">All types</option>
                    @foreach (\App\Models\Event::TYPES as $value => $label)
                        <option value="{{ $value }}" @selected($activeType === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="toolbar-actions">
                <button class="btn btn-primary btn-sm" type="submit">Apply</button>
                @if ($filtered)
                    <a class="btn btn-ghost btn-sm" href="{{ route('registrations.index', array_filter(['show' => $show === 'upcoming' ? null : $show])) }}">Clear</a>
                @endif
            </div>
        @endcomponent
    </form>

    @foreach ($groups as $key => $registrations)
        @if ($show === 'all' && $registrations->isEmpty())
            @continue
        @endif
        <section class="feed-month" aria-labelledby="passes-{{ $key }}">
            <h2 class="feed-month-title" id="passes-{{ $key }}">
                {{ $headings[$key] }}
                <span>{{ $registrations->count() }} {{ Str::plural('pass', $registrations->count()) }}</span>
            </h2>
            @if ($registrations->isEmpty())
                <div class="empty">
                    @include('partials.icon', ['name' => 'ticket', 'class' => 'icon-lg'])
                    {{ $filtered ? 'No passes match that search.' : $empty[$key] }}
                    <br><a href="{{ route('events.index') }}">Browse the catalog</a>
                </div>
            @else
                <ol class="ticket-grid">
                    @foreach ($registrations as $registration)
                        @include('partials.pass-card', ['registration' => $registration])
                    @endforeach
                </ol>
            @endif
        </section>
    @endforeach

    @if ($show === 'all' && $counts['all'] === 0)
        <div class="empty">
            @include('partials.icon', ['name' => 'ticket', 'class' => 'icon-lg'])
            {{ $filtered ? 'No passes match that search.' : 'You have not registered for any events yet.' }}
            <br><a href="{{ route('events.index') }}">Browse the catalog</a>
        </div>
    @endif
@endsection
