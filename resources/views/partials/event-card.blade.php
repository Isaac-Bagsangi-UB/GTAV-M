{{--
    One event in the feed, drawn as an entry ticket: venue photo with the date tile and a short
    registration state, the type, title, date and place, then a stub with the price and seats left.
    A ribbon shows the visitor's own link to the event.
    Expects: $event (with chapter and confirmed_registrations_count loaded).
    Optional: $connection ('pass', 'speaking' or 'manage'), $eager for the first cards on a page.
--}}
@php
    // An announced cancellation stays in the feed with its own state, so nobody plans around it.
    $state = $event->status === 'cancelled' ? 'cancelled' : $event->registrationState();
    $fill = $event->fillPercent();
    $seatsLeft = $event->seatsLeft();
    $daysAway = (int) now()->startOfDay()->diffInDays($event->starts_at->copy()->startOfDay(), false);
    $when = match (true) {
        $event->starts_at->isPast() => 'Happening now',
        $daysAway === 0 => 'Today',
        $daysAway === 1 => 'Tomorrow',
        $daysAway <= 14 => 'In '.$daysAway.' days',
        default => null,
    };
    $urgency = match (true) {
        $state !== 'open' => null,
        $seatsLeft <= 5 => 'Only '.$seatsLeft.' '.Str::plural('seat', $seatsLeft).' left',
        $fill >= 75 => 'Filling fast',
        default => null,
    };
    $ribbons = [
        'pass' => ['ticket', 'You have a pass'],
        'speaking' => ['mic', 'You are speaking'],
        'manage' => ['shield', 'Your chapter'],
    ];
    $connection ??= null;
    $shortState = [
        'open' => 'Open',
        'not_open' => 'Opens soon',
        'closed' => 'Closed',
        'full' => 'Sold out',
        'ended' => 'Ended',
        'cancelled' => 'Cancelled',
    ][$state] ?? $event->stateLabel();
@endphp
<li @class(['ticket-card', 'is-mine' => $connection, 'is-hot' => $urgency, 'is-cancelled' => $state === 'cancelled'])>
    <a class="ticket-card-link" href="{{ route('events.show', $event) }}">
        <div class="ticket-card-media">
            @include('partials.event-cover', ['event' => $event, 'variant' => 'card', 'eager' => $eager ?? false])
            <div class="ticket-card-date" aria-hidden="true">
                <span>{{ $event->starts_at->format('M') }}</span>
                <strong>{{ $event->starts_at->format('j') }}</strong>
            </div>
            <span class="ticket-card-state state-{{ $state }}" title="{{ $state === 'cancelled' ? 'Cancelled: '.$event->cancellation_reason : $event->stateLabel() }}">{{ $shortState }}</span>
            @if ($connection)
                <span class="ticket-card-ribbon ribbon-{{ $connection }}">@include('partials.icon', ['name' => $ribbons[$connection][0]]){{ $ribbons[$connection][1] }}</span>
            @endif
        </div>

        <div class="ticket-card-body">
            <p class="ticket-card-eyebrow">
                <span>{{ $event->typeLabel() }}</span>
                @if ($when)<span @class(['ticket-card-when', 'is-live' => $event->starts_at->isPast()])>{{ $when }}</span>@endif
            </p>
            <h3 title="{{ $event->title }}">{{ $event->title }}</h3>
            @if ($event->parent)
                <p class="ticket-card-parent">Part of {{ $event->parent->title }}</p>
            @endif
            @php $place = $event->venue.($event->city ? ', '.$event->city : ''); @endphp
            {{-- One line per fact, so every card has the same shape; the full text shows on hover. --}}
            <ul class="ticket-card-meta">
                <li class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></li>
                <li class="meta">@include('partials.icon', ['name' => 'pin'])<span title="{{ $place }} · {{ $event->chapter->name }}">{{ $place }}</span></li>
            </ul>
        </div>

        <div class="ticket-card-stub">
            <span class="price">{{ $event->priceLabel() }}</span>
            <div class="ticket-card-seats">
                <span class="ticket-card-label">{{ $urgency ?? number_format($seatsLeft).' of '.number_format($event->capacity).' left' }}</span>
                <span class="meter {{ $fill >= 75 ? 'hot' : '' }}" role="img" aria-label="{{ $fill }}% of seats taken"><span style="width: {{ $fill }}%"></span></span>
            </div>
            <span class="ticket-card-go" aria-hidden="true">@include('partials.icon', ['name' => 'arrow'])</span>
        </div>
    </a>
</li>
