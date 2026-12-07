{{--
    The featured event at the top of the home page: a large venue photo beside the key facts and a call to action.
    Expects: $event (with chapter and confirmed_registrations_count loaded).
--}}
@php
    $state = $event->registrationState();
    $fill = $event->fillPercent();
@endphp
<article class="event-feature">
    <a class="event-feature-media" href="{{ route('events.show', $event) }}" tabindex="-1" aria-hidden="true">
        @include('partials.event-cover', ['event' => $event, 'variant' => 'feature', 'eager' => true])
    </a>
    <div class="event-feature-body">
        <div class="event-row-tags">
            <span class="badge badge-type">{{ $event->typeLabel() }}</span>
            <span class="badge badge-{{ $state }}">{{ $event->stateLabel() }}</span>
        </div>
        <p class="event-feature-chapter">{{ $event->chapter->name }}</p>
        <h3><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a></h3>
        <div class="event-feature-facts">
            <div class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></div>
            <div class="meta">@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}@if ($event->city), {{ $event->city }}@endif</span></div>
        </div>
        <div class="event-feature-foot">
            <div class="event-feature-seats">
                <span class="price">{{ $event->priceLabel() }}</span>
                <span class="small muted">{{ number_format($event->seatsLeft()) }} of {{ number_format($event->capacity) }} seats left</span>
                <span class="meter {{ $fill >= 85 ? 'hot' : '' }}"><span style="width: {{ $fill }}%"></span></span>
            </div>
            <a class="btn btn-primary" href="{{ route('events.show', $event) }}">{{ $state === 'open' ? 'View and register' : 'View event' }}</a>
        </div>
    </div>
</article>
