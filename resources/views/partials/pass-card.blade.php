{{--
    One of the attendee's passes, in the same compact shape as the event cards: venue photo with the date tile and
    the pass state, the type, title, date and place, then a stub with the reference code and the next action
    (entry pass, certificate or register again).
    Expects: $registration (with event, event.chapter and event.materials_count loaded).
--}}
@php
    $event = $registration->event;
    $eventCancelled = $event->status === 'cancelled';
    $ticketValid = $registration->isConfirmed() && ! $eventCancelled;
    [$stateClass, $stateLabel] = match (true) {
        $eventCancelled => ['cancelled', 'Event cancelled'],
        $registration->isPending() => ['pending', 'Payment pending'],
        $registration->transactionState() === 'failed' => ['cancelled', 'Payment not accepted'],
        ! $registration->isConfirmed() => ['cancelled', 'Cancelled'],
        $event->ends_at->isPast() => $registration->checked_in_at ? ['attended', 'Attended'] : ['missed', 'Did not attend'],
        (bool) $registration->checked_in_at => ['attended', 'Checked in '.$registration->checked_in_at->format('g:i A')],
        $event->starts_at->isPast() => ['live', 'Happening now'],
        default => ['upcoming', $event->starts_at->isToday() ? 'Today' : 'In '.(int) now()->startOfDay()->diffInDays($event->starts_at->copy()->startOfDay()).' days'],
    };
    $place = $event->venue.($event->city ? ', '.$event->city : '');
@endphp
<li class="ticket-card pass-card" @if ($registration->isPending()) data-pending-registration="{{ route('registrations.status', $registration) }}" @endif>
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
                @if ($ticketValid && $event->materials_count > 0)
                    <li class="meta">@include('partials.icon', ['name' => 'file'])<span><a href="{{ route('events.show', $event) }}#materials">{{ $event->materials_count }} {{ Str::plural('material', $event->materials_count) }} to download</a></span></li>
                @endif
            </ul>
            @if ($eventCancelled)
                <p class="pass-card-notice" role="note">@include('partials.icon', ['name' => 'alert'])<span>This event was cancelled{{ $event->cancellation_reason ? ': '.$event->cancellation_reason : '.' }} Your ticket is no longer valid.</span></p>
            @elseif ($registration->isPending())
                <p class="pass-card-notice is-pending" role="note">@include('partials.icon', ['name' => 'clock'])<span>Your seat is held while we check your {{ strtolower($registration->paymentMethodLabel() ?? 'payment') }} (ref. <span class="mono">{{ $registration->payment_reference }}</span>). Your pass is issued once it is verified.</span></p>
            @elseif ($registration->transactionState() === 'failed' && $registration->rejection_reason)
                <p class="pass-card-notice" role="note">@include('partials.icon', ['name' => 'alert'])<span>Payment not accepted: {{ $registration->rejection_reason }}</span></p>
            @endif
            @if ($registration->refund_status)
                <p @class(['pass-card-notice', 'is-pending' => $registration->refund_status === 'requested', 'is-ok' => $registration->refund_status === 'refunded'])>
                    @include('partials.icon', ['name' => $registration->refund_status === 'refunded' ? 'check' : 'clock'])
                    <span>{{ \App\Models\Registration::REFUND_STATUSES[$registration->refund_status] }}
                        @if ($registration->refund_status === 'refunded') · ${{ number_format((float) $registration->refunded_amount, 2) }} on {{ $registration->refunded_at->format('M j, Y') }}@endif
                        @if ($registration->refund_status === 'declined' && $registration->refund_note) · {{ $registration->refund_note }}@endif
                    </span>
                </p>
            @elseif ($registration->canRequestRefund())
                <details class="pass-card-refund">
                    <summary class="link-button">Request a refund of ${{ number_format((float) $registration->amount_paid, 2) }}</summary>
                    <form method="POST" action="{{ route('registrations.refund', $registration) }}">
                        @csrf
                        <label class="sr-only" for="refund-reason-{{ $registration->id }}">Why are you asking for a refund?</label>
                        <textarea id="refund-reason-{{ $registration->id }}" name="reason" rows="2" maxlength="1000" required minlength="5" placeholder="Why are you asking for a refund?"></textarea>
                        <button class="btn btn-sm" type="submit">Send refund request</button>
                    </form>
                </details>
            @endif
            @if ($registration->canCancel() && ! $eventCancelled)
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
                @if ($eventCancelled)
                    <span class="pass-card-note">Ticket void</span>
                @elseif ($registration->isPending())
                    <span class="pass-card-note" data-pending-label>Awaiting verification</span>
                @elseif (! $registration->isConfirmed())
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
