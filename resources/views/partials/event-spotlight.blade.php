{{--
    The flagship event, shown large before everything else: venue photo behind the title, a countdown,
    what is inside it, seats left and one clear call to action.
    Expects: $event from Event::spotlight() (chapter, confirmed_registrations_count and sessions_count loaded).
--}}
@php
    $state = $event->registrationState();
    $fill = $event->fillPercent();
    $daysAway = (int) now()->startOfDay()->diffInDays($event->starts_at->copy()->startOfDay(), false);
    $countdown = match (true) {
        $event->starts_at->isPast() => ['Live', 'now'],
        $daysAway === 0 => ['Today', ''],
        default => [$daysAway, Str::plural('day', $daysAway).' to go'],
    };
@endphp
<article class="spotlight">
    <div class="spotlight-media" aria-hidden="true">
        @include('partials.event-cover', ['event' => $event, 'variant' => 'feature', 'eager' => true])
    </div>
    <div class="spotlight-body">
        <div class="spotlight-eyebrow">
            <span class="spotlight-flag">@include('partials.icon', ['name' => 'globe'])Flagship event</span>
            <span>{{ $event->typeLabel() }} · {{ $event->chapter->name }}</span>
        </div>
        <h2 class="spotlight-title"><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a></h2>
        <ul class="spotlight-facts">
            <li class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></li>
            <li class="meta">@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}@if ($event->city), {{ $event->city }}@endif</span></li>
            @if ($event->sessions_count)
                <li class="meta">@include('partials.icon', ['name' => 'mic'])<span>{{ $event->sessions_count }} {{ Str::plural('session', $event->sessions_count) }} inside</span></li>
            @endif
        </ul>
        <div class="spotlight-foot">
            <div class="spotlight-countdown">
                <strong>{{ $countdown[0] }}</strong><span>{{ $countdown[1] }}</span>
            </div>
            <div class="spotlight-seats">
                <span class="price">{{ $event->priceLabel() }}</span>
                <span class="small">{{ number_format($event->seatsLeft()) }} of {{ number_format($event->capacity) }} seats left</span>
                <span class="meter {{ $fill >= 75 ? 'hot' : '' }}"><span style="width: {{ $fill }}%"></span></span>
            </div>
            <a class="btn btn-primary" href="{{ route('events.show', $event) }}">{{ $state === 'open' ? 'Reserve your seat' : 'See the event' }}</a>
        </div>
    </div>
</article>
