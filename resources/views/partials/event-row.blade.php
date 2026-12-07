{{--
    One event in the agenda list: date tile, venue photo, title with chapter and venue, status, price and seats.
    On wide screens it is a single row; on phones the photo goes on top and the details stack underneath.
    Expects: $event (with chapter and confirmed_registrations_count loaded). Optional: $eager for the first row on a page.
--}}
@php
    $state = $event->registrationState();
    $fill = $event->fillPercent();
@endphp
<li>
    <a class="event-row" href="{{ route('events.show', $event) }}">
        <div class="event-row-date" aria-hidden="true">
            <span>{{ $event->starts_at->format('M') }}</span>
            <strong>{{ $event->starts_at->format('j') }}</strong>
            <span>{{ $event->starts_at->format('D') }}</span>
        </div>

        <div class="event-row-media">
            @include('partials.event-cover', ['event' => $event, 'variant' => 'thumb', 'eager' => $eager ?? false])
        </div>

        <div class="event-row-body">
            <div class="event-row-tags">
                <span class="badge badge-type">{{ $event->typeLabel() }}</span>
                <span class="badge badge-{{ $state }}">{{ $event->stateLabel() }}</span>
            </div>
            <h3>{{ $event->title }}</h3>
            <div class="event-row-meta muted small">
                <span class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></span>
                <span class="meta">@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}@if ($event->city), {{ $event->city }}@endif</span></span>
                <span class="meta">@include('partials.icon', ['name' => 'globe'])<span>{{ $event->chapter->name }}</span></span>
            </div>
        </div>

        <div class="event-row-side">
            <span class="price">{{ $event->priceLabel() }}</span>
            <span class="small muted">{{ number_format($event->seatsLeft()) }} of {{ number_format($event->capacity) }} seats left</span>
            <span class="meter {{ $fill >= 85 ? 'hot' : '' }}"><span style="width: {{ $fill }}%"></span></span>
        </div>

        <span class="event-row-go">@include('partials.icon', ['name' => 'arrow'])</span>
    </a>
</li>
