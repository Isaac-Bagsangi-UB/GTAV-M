@extends('layouts.app')

@section('title', 'Assigned events')
@section('noindex', '1')

@section('content')
    <div class="gate">
        <header class="gate-head">
            <div>
                <p class="eyebrow">Gate operations</p>
                <h1>Assigned events</h1>
                <p class="muted">Only events your chapter manager assigned to you appear here. Scanning opens {{ \App\Models\Event::ADMISSION_OPENS_HOURS_BEFORE }} hours before an event starts and closes when it ends.</p>
            </div>
        </header>

        @if ($events->isEmpty())
            <div class="gate-panel gate-empty">
                @include('partials.icon', ['name' => 'calendar', 'class' => 'icon-lg'])
                <h2>No assigned events</h2>
                <p class="muted">You are not assigned to any event that is on now or coming up.</p>
            </div>
        @else
            <ul class="gate-events">
                @foreach ($events as $event)
                    @php $state = $event->admissionState(); @endphp
                    <li class="gate-panel gate-event-card">
                        <div class="gate-event-main">
                            <h2>{{ $event->title }}</h2>
                            <ul class="gate-event-meta">
                                <li>@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }} · {{ $event->starts_at->format('g:i A') }}</span></li>
                                <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}{{ $event->city ? ', '.$event->city : '' }}</span></li>
                                <li>@include('partials.icon', ['name' => 'check'])<span>Assignment active · all gates</span></li>
                            </ul>
                        </div>
                        <div class="gate-event-side">
                            <span @class(['gate-admission', 'is-'.$state])>
                                @include('partials.icon', ['name' => $state === 'open' ? 'check' : 'clock'])
                                {{ $event->admissionLabel() }}
                            </span>
                            @if ($state === 'open')
                                <a class="btn btn-primary" href="{{ route('gate.scanner', ['event' => $event->id]) }}">@include('partials.icon', ['name' => 'scan'])Scan this event</a>
                            @else
                                <button class="btn" type="button" disabled aria-disabled="true">Not open for scanning</button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
