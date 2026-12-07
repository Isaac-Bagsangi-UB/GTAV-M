@extends('layouts.app')

@section('title', 'My sessions')
@section('noindex', '1')

@php
    $headings = ['upcoming' => 'Upcoming', 'past' => 'Past sessions'];
    $empty = ['upcoming' => 'You have no upcoming sessions.', 'past' => 'You have no past sessions yet.'];
@endphp

@section('content')
    <div class="page-head feed-head">
        <div>
            <div class="eyebrow">{{ auth()->user()->company ?: 'Guest speaker' }}</div>
            <h1>My sessions</h1>
            <p class="feed-lead">
                <strong>{{ $counts['upcoming'] }}</strong> upcoming, <strong>{{ $counts['past'] }}</strong> past
                @if ($search !== '') matching your search @endif
            </p>
        </div>
    </div>

    @if ($errors->any())
        <div class="flash flash-error" role="alert">{{ $errors->first() }}</div>
    @endif

    {{-- Same filter bar as the event feed and My passes. --}}
    <form class="toolbar" method="GET" action="{{ route('speaker.sessions') }}" data-clean-query aria-label="Filter my sessions">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ $search }}" placeholder="Search event, city or topic" aria-label="Search my sessions">
        </div>
        <div class="pill-set toolbar-quick" role="group" aria-label="Show">
            @foreach (\App\Http\Controllers\Speaker\SessionController::SHOWS as $value => $label)
                <label class="pill"><input type="radio" name="show" value="{{ $value === 'upcoming' ? '' : $value }}" @checked($show === $value) data-autosubmit><span>{{ $label }} <em>{{ $counts[$value] }}</em></span></label>
            @endforeach
        </div>
        @if ($search !== '')
            <a class="toolbar-clear" href="{{ route('speaker.sessions', array_filter(['show' => $show === 'upcoming' ? null : $show])) }}">Clear search</a>
        @endif
    </form>

    @foreach ($groups as $key => $sessions)
        @if ($show === 'all' && $sessions->isEmpty())
            @continue
        @endif
        <section class="feed-month" aria-labelledby="sessions-{{ $key }}">
            <h2 class="feed-month-title" id="sessions-{{ $key }}">
                {{ $headings[$key] }}
                <span>{{ $sessions->count() }} {{ Str::plural('session', $sessions->count()) }}</span>
            </h2>
            @if ($sessions->isEmpty())
                <div class="empty">
                    @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
                    {{ $search !== '' ? 'No sessions match that search.' : $empty[$key] }}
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

    @if ($show === 'all' && $counts['all'] === 0)
        <div class="empty">
            @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
            {{ $search !== '' ? 'No sessions match that search.' : 'You have not been assigned to any event yet. A chapter manager will add you to a session.' }}
        </div>
    @endif
@endsection
