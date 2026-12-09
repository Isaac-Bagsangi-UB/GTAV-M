@extends('layouts.app')

@section('title', 'My assigned events')
@section('noindex', '1')

@php
    $empty = [
        'upcoming' => 'No upcoming events. Invitations you accept and proposals that are accepted appear here.',
        'ongoing' => 'None of your events is happening right now.',
        'completed' => 'No completed events yet.',
        'cancelled' => 'None of your events was cancelled.',
    ];
@endphp

@section('content')
    <div class="att-head sp-head">
        <div>
            <p class="eyebrow">Speaker portal</p>
            <h1>My assigned events</h1>
            <p class="muted">Events you are confirmed to speak at. Cancelled events stay here for your records.</p>
        </div>
    </div>

    @include('speaker.partials.requests', ['invitations' => $invitations, 'proposals' => collect()])

    <nav class="seg-tabs" aria-label="Filter events">
        @foreach (\App\Http\Controllers\Speaker\PortalController::EVENT_FILTERS as $key => $label)
            <a @class(['seg-tab', 'is-active' => $show === $key]) href="{{ route('speaker.events', $key === 'upcoming' ? [] : ['show' => $key]) }}" @if ($show === $key) aria-current="page" @endif>
                {{ $label }} <span class="seg-count">{{ $counts[$key] }}</span>
            </a>
        @endforeach
    </nav>

    @if ($events->isEmpty())
        <div class="att-panel att-empty">
            @include('partials.icon', ['name' => 'calendar', 'class' => 'icon-lg'])
            <p>{{ $empty[$show] }}</p>
        </div>
    @else
        <ul class="sp-event-list">
            @foreach ($events as $event)
                @php
                    $p = $event->pivot;
                    $mine = $materials->get($event->id, collect());
                    $cancelled = $event->status === 'cancelled';
                @endphp
                <li @class(['sp-event', 'is-cancelled' => $cancelled])>
                    <div class="sp-event-main">
                        <div class="sp-event-badges">
                            <span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}</span>
                            @if ($cancelled)
                                <span class="badge badge-speaker-declined">Engagement cancelled</span>
                            @else
                                <span class="badge badge-speaker-confirmed">Confirmed speaker</span>
                            @endif
                        </div>
                        <h2><a href="{{ route('speaker.sessions.show', $event) }}">{{ $event->title }}</a></h2>
                        @if ($event->parent)<p class="sp-part-of">Part of {{ $event->parent->title }}</p>@endif
                        <ul class="att-meta">
                            <li>@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></li>
                            <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $p->placeLabel($event) }}</span></li>
                            <li>@include('partials.icon', ['name' => 'mic'])<span>{{ $p->topic ?: 'Topic to be confirmed' }} · {{ $p->slotLabel($event) }}</span></li>
                        </ul>
                        @if ($cancelled)
                            <p class="sp-note is-bad">This event was cancelled{{ $event->cancellation_reason ? ': '.$event->cancellation_reason : '' }}. The speaking engagement is no longer active; your assignment and files are kept for the record.</p>
                        @endif
                    </div>
                    <div class="sp-event-side">
                        <p class="sp-label">Materials</p>
                        <p class="sp-event-files">
                            {{ $mine->count() }} {{ \Illuminate\Support\Str::plural('file', $mine->count()) }}
                            @if ($mine->where('status', 'pending')->count()) · {{ $mine->where('status', 'pending')->count() }} awaiting review @endif
                            @if ($mine->where('status', 'rejected')->count()) · <span class="sp-warn">{{ $mine->where('status', 'rejected')->count() }} need changes</span> @endif
                        </p>
                        @if ($p->materials_due_at && ! $cancelled)
                            <p class="muted small">Due {{ $p->materials_due_at->format('M j, g:i A') }}{{ $p->materialsDeadlinePassed() ? ' (passed)' : '' }}</p>
                        @endif
                        <a class="btn btn-sm" href="{{ route('speaker.sessions.show', $event) }}">{{ $cancelled || $event->ends_at->isPast() ? 'View record' : 'Open session' }}</a>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="sp-pager">{{ $events->links() }}</div>
    @endif

    @if ($proposals->isNotEmpty())
        <section class="att-panel sp-section" id="proposals" aria-labelledby="sp-proposals-title">
            <div class="att-panel-head"><h2 id="sp-proposals-title">My proposals</h2></div>
            <ul class="ss-request-list">
                @foreach ($proposals as $proposal)
                    <li class="ss-request">
                        <div>
                            <strong>{{ $proposal->topic }}</strong>
                            <span class="badge badge-proposal-{{ $proposal->status }}">{{ $proposal->statusLabel() }}</span>
                            <p class="small muted">{{ $proposal->event->title }} · {{ $proposal->event->dateRange() }}</p>
                            @if ($proposal->status === 'declined' && $proposal->decision_note)
                                <p class="small">Note from the organisers: {{ $proposal->decision_note }}</p>
                            @endif
                        </div>
                        @if ($proposal->isPending())
                            <form method="POST" action="{{ route('speaker.proposals.withdraw', $proposal) }}" data-confirm="Withdraw your proposal “{{ $proposal->topic }}”?" data-confirm-action="Withdraw proposal">
                                @csrf
                                <button class="btn btn-ghost btn-sm" type="submit">Withdraw</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="att-panel sp-section" id="open-calls" aria-labelledby="sp-calls-title">
        <div class="att-panel-head"><h2 id="sp-calls-title">Open calls for speakers</h2></div>
        <p class="muted small">Events looking for speakers. Send a proposal from the event page; the chapter reviews each one before anything is confirmed.</p>
        @if ($openCalls->isEmpty())
            <p class="muted">No event is taking speaker proposals at the moment.</p>
        @else
            <ul class="att-list sp-plain-list">
                @foreach ($openCalls as $call)
                    <li>
                        <span class="att-date"><span>{{ $call->starts_at->format('M') }}</span><strong>{{ $call->starts_at->format('j') }}</strong></span>
                        <span class="att-list-text">
                            <a href="{{ route('events.show', $call) }}#speak">{{ $call->title }}</a>
                            <span class="muted small">{{ $call->chapter->name }} · {{ $call->city ?: $call->venue }}{{ $call->speaker_proposals_close_at ? ' · proposals close '.$call->speaker_proposals_close_at->format('M j') : '' }}</span>
                        </span>
                        <a class="btn btn-sm" href="{{ route('events.show', $call) }}#speak">Apply</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
