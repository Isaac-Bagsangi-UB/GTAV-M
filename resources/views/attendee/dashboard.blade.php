@extends('layouts.app')

@section('title', 'Dashboard')
@section('noindex', '1')

@php
    $firstName = $user->first_name ?: $user->name;
    $cards = [
        ['label' => 'My registrations', 'value' => $counts['registrations'], 'icon' => 'list', 'route' => 'registrations.index', 'detail' => $pendingCount ? $pendingCount.' awaiting payment check' : 'Active, cancelled ones excluded'],
        ['label' => 'My tickets', 'value' => $counts['tickets'], 'icon' => 'ticket', 'route' => 'attendee.tickets', 'detail' => 'Valid entry passes'],
        ['label' => 'My certificates', 'value' => $counts['certificates'], 'icon' => 'star', 'route' => 'attendee.certificates', 'detail' => 'Ready to download'],
        ['label' => 'Upcoming events', 'value' => $counts['upcoming'], 'icon' => 'calendar', 'route' => 'registrations.index', 'detail' => 'Registered and still ahead'],
    ];
    $hour = (int) now()->format('G');
    $ring = $participation['rate'];
@endphp

@section('content')
    <div class="att-head">
        <div>
            <p class="eyebrow">{{ now()->format('l, F j') }}</p>
            <h1>Welcome back, {{ $firstName }}!</h1>
            <p class="muted">
                @if ($next)
                    Your next event is <strong>{{ $next->event->title }}</strong>, {{ $next->event->starts_at->isToday() ? 'today' : $next->event->starts_at->diffForHumans(['parts' => 1]) }}.
                @else
                    You have no upcoming events. Browse the catalog to find your next one.
                @endif
            </p>
        </div>
        <a class="btn btn-primary" href="{{ route('events.index') }}">@include('partials.icon', ['name' => 'compass'])Browse events</a>
    </div>

    @if ($cancelledEvents->isNotEmpty())
        <section class="att-alerts" aria-label="Cancelled events">
            @foreach ($cancelledEvents as $registration)
                <div class="signal-inline signal-critical" role="note">
                    @include('partials.icon', ['name' => 'alert'])
                    <div>
                        <strong>{{ $registration->event->title }} was cancelled</strong>
                        <p>
                            Your ticket <span class="mono">{{ $registration->reference_code }}</span> is no longer valid.
                            @if ($registration->refund_status)
                                {{ \App\Models\Registration::REFUND_STATUSES[$registration->refund_status] }}@if ($registration->refund_status === 'refunded') (${{ number_format((float) $registration->refunded_amount, 2) }}{{ $registration->payment_status === \App\Models\Registration::PAYMENT_PARTIALLY_REFUNDED ? ' of $'.number_format((float) $registration->amount_paid, 2) : '' }})@endif.
                            @elseif ($registration->canRequestRefund())
                                You can ask for a refund of ${{ number_format((float) $registration->amount_paid, 2) }}.
                            @endif
                        </p>
                        @if (! $registration->refund_status && $registration->canRequestRefund())
                            <a class="signal-action" href="{{ route('registrations.index', ['show' => 'cancelled']) }}">Request a refund @include('partials.icon', ['name' => 'arrow'])</a>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    <nav class="att-stats" aria-label="Summary">
        @foreach ($cards as $card)
            <a class="att-stat" href="{{ route($card['route']) }}">
                <span class="att-stat-icon">@include('partials.icon', ['name' => $card['icon']])</span>
                <span class="att-stat-label">{{ $card['label'] }}</span>
                <strong class="att-stat-value">{{ number_format($card['value']) }}</strong>
                <span class="att-stat-detail">{{ $card['detail'] }}</span>
            </a>
        @endforeach
    </nav>

    <div class="att-grid">
        <section class="att-panel att-next" aria-labelledby="att-next-title">
            <div class="att-panel-head">
                <h2 id="att-next-title">Upcoming event</h2>
                @if ($counts['upcoming'] > 1)<a href="{{ route('registrations.index') }}">View all {{ $counts['upcoming'] }}</a>@endif
            </div>
            @if ($next)
                @php $event = $next->event; @endphp
                <article class="att-feature">
                    <a class="att-feature-media" href="{{ route('events.show', $event) }}" tabindex="-1" aria-hidden="true">
                        @include('partials.event-cover', ['event' => $event, 'variant' => 'card', 'eager' => true])
                    </a>
                    <div class="att-feature-body">
                        <p class="eyebrow">{{ $event->typeLabel() }}</p>
                        <h3><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a></h3>
                        <ul class="att-meta">
                            <li>@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }}</span></li>
                            <li>@include('partials.icon', ['name' => 'clock'])<span>{{ $event->starts_at->format('g:i A') }}</span></li>
                            <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}{{ $event->city ? ', '.$event->city : '' }}</span></li>
                        </ul>
                        @if ($next->isPending())
                            <div class="signal-inline signal-pending" role="status" data-pending-registration="{{ route('registrations.status', $next) }}">
                                @include('partials.icon', ['name' => 'clock'])
                                <div><strong data-pending-label>Payment awaiting verification</strong><p>Your seat is held. The entry pass is issued once the payment is checked.</p></div>
                            </div>
                        @else
                            <div class="att-feature-actions">
                                <span class="att-chip is-ok">@include('partials.icon', ['name' => 'check'])Registered · <span class="mono">{{ $next->reference_code }}</span></span>
                                <a class="btn btn-primary btn-sm" data-download href="{{ route('registrations.pass', $next) }}">@include('partials.icon', ['name' => 'download'])Entry pass</a>
                                <a class="btn btn-sm" href="{{ route('events.show', $event) }}">Event details</a>
                            </div>
                        @endif
                    </div>
                </article>
                @if ($upcoming->isNotEmpty())
                    <ul class="att-list" aria-label="Later events">
                        @foreach ($upcoming as $registration)
                            <li>
                                <span class="att-date"><span>{{ $registration->event->starts_at->format('M') }}</span><strong>{{ $registration->event->starts_at->format('j') }}</strong></span>
                                <span class="att-list-text">
                                    <a href="{{ route('events.show', $registration->event) }}">{{ $registration->event->title }}</a>
                                    <span class="muted small">{{ $registration->event->city ?: $registration->event->venue }}</span>
                                </span>
                                <span @class(['att-chip', 'is-pending' => $registration->isPending(), 'is-ok' => ! $registration->isPending()])>{{ $registration->isPending() ? 'Payment pending' : 'Confirmed' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @else
                <div class="att-empty">
                    @include('partials.icon', ['name' => 'calendar', 'class' => 'icon-lg'])
                    <p>No upcoming events yet.</p>
                    <a class="btn btn-sm" href="{{ route('events.index') }}">Find an event</a>
                </div>
            @endif
        </section>

        <section class="att-panel att-updates" aria-labelledby="att-updates-title">
            <div class="att-panel-head">
                <h2 id="att-updates-title">Important updates</h2>
                <a href="{{ route('notifications.index') }}">View all @if ($unread)<span class="seg-count">{{ $unread }}</span>@endif</a>
            </div>
            <ul class="signal-list att-timeline" data-att-updates>
                @forelse ($notifications as $item)
                    @include('partials.signal-item', ['item' => $item])
                @empty
                    <li class="signal-empty" data-att-updates-empty>No updates yet. Payment checks, ticket changes and event news appear here as they happen.</li>
                @endforelse
            </ul>
        </section>

        <section class="att-panel att-status" aria-labelledby="att-status-title">
            <div class="att-panel-head"><h2 id="att-status-title">My event status</h2></div>
            @if ($ring === null)
                <div class="att-empty">
                    @include('partials.icon', ['name' => 'chart', 'class' => 'icon-lg'])
                    <p>Your participation appears here after your first event.</p>
                </div>
            @else
                <div class="att-ring-wrap">
                    <div class="att-ring" style="--value: {{ $ring }}" role="img" aria-label="Attended {{ $participation['attended'] }} of {{ $participation['finished'] }} past events ({{ $ring }} percent)">
                        <strong>{{ $ring }}%</strong><span>attended</span>
                    </div>
                    <p class="muted small">Checked in at {{ $participation['attended'] }} of {{ $participation['finished'] }} past {{ Str::plural('event', $participation['finished']) }}.</p>
                </div>
            @endif
            <dl class="att-legend">
                <div><dt><span class="att-dot is-gold" aria-hidden="true"></span>Upcoming</dt><dd>{{ $counts['upcoming'] }}</dd></div>
                <div><dt><span class="att-dot is-green" aria-hidden="true"></span>Attended</dt><dd>{{ $participation['attended'] }}</dd></div>
                <div><dt><span class="att-dot is-grey" aria-hidden="true"></span>Missed</dt><dd>{{ $participation['missed'] }}</dd></div>
                <div><dt><span class="att-dot is-red" aria-hidden="true"></span>Cancelled</dt><dd>{{ $participation['cancelled'] }}</dd></div>
            </dl>
        </section>

        <section class="att-panel att-actions" aria-labelledby="att-actions-title">
            <div class="att-panel-head"><h2 id="att-actions-title">Quick actions</h2></div>
            <ul class="att-action-grid">
                <li><a href="{{ route('events.index') }}">@include('partials.icon', ['name' => 'compass'])<span>Browse events</span></a></li>
                <li><a href="{{ route('attendee.tickets') }}">@include('partials.icon', ['name' => 'ticket'])<span>My tickets</span></a></li>
                <li><a href="{{ route('attendee.certificates') }}">@include('partials.icon', ['name' => 'download'])<span>Certificates</span></a></li>
                <li><a href="{{ route('attendee.materials') }}">@include('partials.icon', ['name' => 'file'])<span>Materials</span></a></li>
                <li><a href="{{ route('profile.edit') }}">@include('partials.icon', ['name' => 'user'])<span>My profile</span></a></li>
                <li><a href="{{ route('contact') }}">@include('partials.icon', ['name' => 'help'])<span>Contact support</span></a></li>
            </ul>
        </section>
    </div>
@endsection
