@extends('layouts.app')

@section('title', 'My sessions')
@section('noindex', '1')

@php
    $tabs = ['upcoming' => 'Upcoming', 'past' => 'Past', 'all' => 'All'];
@endphp

@section('content')
    <div class="att-head sp-head">
        <div>
            <p class="eyebrow">Speaker portal</p>
            <h1>My sessions</h1>
            <p class="muted">Your speaking slots, as the organisers set them up. Times, rooms and instructions come from the event's chapter.</p>
        </div>
    </div>

    <nav class="seg-tabs" aria-label="Filter sessions">
        @foreach ($tabs as $key => $label)
            <a @class(['seg-tab', 'is-active' => $show === $key]) href="{{ route('speaker.sessions', $key === 'upcoming' ? [] : ['show' => $key]) }}" @if ($show === $key) aria-current="page" @endif>
                {{ $label }} <span class="seg-count">{{ $counts[$key] }}</span>
            </a>
        @endforeach
    </nav>

    @if ($sessions->isEmpty())
        <div class="att-panel att-empty">
            @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
            <p>{{ $show === 'past' ? 'No past sessions yet.' : 'No sessions scheduled.' }}</p>
            <a class="btn btn-sm" href="{{ route('speaker.events') }}#open-calls">See open calls for speakers</a>
        </div>
    @else
        <ol class="sp-schedule">
            @foreach ($sessions as $session)
                @php
                    $p = $session->pivot;
                    $start = $p->session_starts_at ?? $session->starts_at;
                    $mine = $materials->get($session->id, collect());
                    $live = $session->starts_at->isPast() && $session->ends_at->isFuture();
                @endphp
                <li class="sp-slot">
                    <time class="att-date sp-slot-date" datetime="{{ $start->toIso8601String() }}"><span>{{ $start->format('M') }}</span><strong>{{ $start->format('j') }}</strong><span>{{ $start->format('D') }}</span></time>
                    <div class="sp-slot-body">
                        <div class="sp-event-badges">
                            @if ($live)<span class="att-chip is-pending">Happening now</span>@elseif ($session->ends_at->isPast())<span class="att-chip">Completed</span>@else<span class="att-chip is-ok">Scheduled</span>@endif
                        </div>
                        <h2><a href="{{ route('speaker.sessions.show', $session) }}">{{ $p->topic ?: 'Topic to be confirmed' }}</a></h2>
                        <p class="sp-slot-event">{{ $session->title }}@if ($session->parent) · part of {{ $session->parent->title }}@endif</p>
                        <ul class="att-meta">
                            <li>@include('partials.icon', ['name' => 'clock'])<span>{{ $p->slotLabel($session) }}</span></li>
                            <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $p->placeLabel($session) }}</span></li>
                        </ul>
                    </div>
                    <div class="sp-slot-side">
                        <p class="small">{{ $mine->count() }} {{ \Illuminate\Support\Str::plural('file', $mine->count()) }} submitted</p>
                        @if ($p->materials_due_at && $session->ends_at->isFuture())
                            <p @class(['small', 'sp-warn' => $p->materialsDeadlinePassed() || $p->materials_due_at->diffInDays(now(), true) < 3])>Materials due {{ $p->materials_due_at->format('M j, g:i A') }}</p>
                        @endif
                        <a class="btn btn-sm" href="{{ route('speaker.sessions.show', $session) }}">Session details</a>
                    </div>
                </li>
            @endforeach
        </ol>
        <div class="sp-pager">{{ $sessions->links() }}</div>
    @endif
@endsection
