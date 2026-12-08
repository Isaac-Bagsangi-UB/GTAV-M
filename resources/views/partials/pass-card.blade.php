{{--
    One of the attendee's passes, in the same compact shape as the event cards: venue photo with the date tile and
    the pass state, the type, title, date and place, then a stub with the reference code and the next action
    (entry pass, certificate or register again).
    Expects: $registration (with event, event.chapter and event.materials_count loaded).
--}}
@php
    $event = $registration->event;
    [$stateClass, $stateLabel] = match (true) {
        ! $registration->isConfirmed() => ['cancelled', 'Cancelled'],
        $event->ends_at->isPast() => $registration->checked_in_at ? ['attended', 'Attended'] : ['missed', 'Did not attend'],
        (bool) $registration->checked_in_at => ['attended', 'Checked in '.$registration->checked_in_at->format('g:i A')],
        $event->starts_at->isPast() => ['live', 'Happening now'],
        default => ['upcoming', $event->starts_at->isToday() ? 'Today' : 'In '.(int) now()->startOfDay()->diffInDays($event->starts_at->copy()->startOfDay()).' days'],
    };
    $place = $event->venue.($event->city ? ', '.$event->city : '');
@endphp
<li class="ticket-card pass-card">
    <div class="ticket-card-link">
        <a class="ticket-card-media" href="{{ route('events.show', $event) }}" tabindex="-1" aria-hidden="true">
            @include('partials.event-cover', ['event' => $event, 'variant' => 'card'])
            <div class="ticket-card-date">
                <span>{{ $event->starts_at->format('M') }}</span>
                <strong>{{ $event->starts_at->format('j') }}</strong>
            </div>
            <span class="ticket-card-state pass-state-{{ $stateClass }}">{{ $stateLabel }}</span>
        </a>

        <div class="ticket-card-body">
            <p class="ticket-card-eyebrow"><span>{{ $event->typeLabel() }}</span></p>
            <h3 title="{{ $event->title }}"><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a></h3>
            <ul class="ticket-card-meta">
                <li class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></li>
                <li class="meta">@include('partials.icon', ['name' => 'pin'])<span title="{{ $place }}">{{ $place }}</span></li>
                @if ($registration->isConfirmed() && $event->materials_count > 0)
                    <li class="meta">@include('partials.icon', ['name' => 'file'])<span><a href="{{ route('events.show', $event) }}#materials">{{ $event->materials_count }} {{ Str::plural('material', $event->materials_count) }} to download</a></span></li>
                @endif
            </ul>
            @if ($registration->canCancel())
                <form class="pass-card-cancel" method="POST" action="{{ route('registrations.destroy', $registration) }}"
                      data-confirm="Cancel your registration for this event? Your seat is released to other attendees." data-confirm-action="Cancel registration">
                    @csrf
                    @method('DELETE')
                    <button class="link-button" type="submit">Cancel registration</button>
                </form>
            @endif
        </div>

        <div class="ticket-card-stub pass-card-stub">
            <div class="pass-card-ref">
                <span class="ticket-card-label">Reference</span>
                <strong class="mono">{{ $registration->reference_code }}</strong>
            </div>
            <div class="pass-card-actions">
                @if (! $registration->isConfirmed())
                    <a class="btn btn-sm" href="{{ route('events.show', $event) }}">Register again</a>
                @elseif ($event->ends_at->isFuture())
                    <a class="btn btn-primary btn-sm" data-download href="{{ route('registrations.pass', $registration) }}">@include('partials.icon', ['name' => 'download'])Entry pass</a>
                @elseif ($registration->canDownloadCertificate())
                    <a class="btn btn-primary btn-sm" data-download href="{{ route('registrations.certificate', $registration) }}">@include('partials.icon', ['name' => 'download'])Certificate</a>
                @else
                    <span class="pass-card-note" title="Certificates are issued to attendees who checked in.">No certificate</span>
                @endif
            </div>
        </div>
    </div>
</li>
