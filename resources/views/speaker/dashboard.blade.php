@extends('layouts.app')

@section('title', 'Speaker dashboard')
@section('noindex', '1')

@php
    $firstName = collect(explode(' ', $user->name))->first(fn ($word) => ! str_ends_with($word, '.')) ?? $user->name;
    $cards = [
        ['label' => 'Assigned events', 'value' => $counts['assigned'], 'icon' => 'calendar', 'route' => 'speaker.events', 'detail' => 'Confirmed, cancelled ones excluded'],
        ['label' => 'Speaking sessions', 'value' => $counts['sessions'], 'icon' => 'mic', 'route' => 'speaker.sessions', 'detail' => 'Upcoming or happening now'],
        ['label' => 'Submitted materials', 'value' => $counts['materials'], 'icon' => 'file', 'route' => 'speaker.materials', 'detail' => $pendingReview ? $pendingReview.' awaiting review' : 'Files you uploaded'],
        ['label' => 'Certificates', 'value' => $counts['certificates'], 'icon' => 'star', 'route' => 'speaker.certificates', 'detail' => 'Ready to download'],
    ];
@endphp

@section('content')
    <div class="att-head sp-head">
        <div>
            <p class="eyebrow">{{ now()->format('l, F j') }} · Speaker portal</p>
            <h1>Welcome back, {{ $firstName }}!</h1>
            <p class="muted">Manage your assigned events, speaking sessions and presentation materials.</p>
        </div>
    </div>

    {{-- Things that need the speaker: invitations to answer, files sent back, deadlines this week. --}}
    @if ($invitations->isNotEmpty() || $changesRequested->isNotEmpty() || $dueSoon->isNotEmpty())
        <section class="att-alerts" aria-label="Needs your attention">
            @foreach ($invitations as $invitation)
                <div class="signal-inline signal-pending" role="note">
                    @include('partials.icon', ['name' => 'mic'])
                    <div>
                        <strong>Invitation to speak at {{ $invitation->title }}</strong>
                        <p>{{ $invitation->dateRange() }} · {{ $invitation->venue }}@if ($invitation->pivot->topic) · Topic: {{ $invitation->pivot->topic }}@endif. You join the programme once you accept.</p>
                        <a class="signal-action" href="{{ route('speaker.sessions.show', $invitation) }}">Review and reply @include('partials.icon', ['name' => 'arrow'])</a>
                    </div>
                </div>
            @endforeach
            @foreach ($changesRequested as $material)
                <div class="signal-inline signal-failure" role="note">
                    @include('partials.icon', ['name' => 'alert'])
                    <div>
                        <strong>Changes requested: {{ $material->title }}</strong>
                        <p>{{ $material->event->title }}. {{ $material->review_note }}</p>
                        <a class="signal-action" href="{{ route('speaker.sessions.show', $material->event) }}#materials">Upload a new version @include('partials.icon', ['name' => 'arrow'])</a>
                    </div>
                </div>
            @endforeach
            @foreach ($dueSoon as $event)
                <div class="signal-inline signal-pending" role="note">
                    @include('partials.icon', ['name' => 'clock'])
                    <div>
                        <strong>Materials due {{ $event->pivot->materials_due_at->format('M j, g:i A') }}</strong>
                        <p>Nothing uploaded yet for {{ $event->title }}.</p>
                        <a class="signal-action" href="{{ route('speaker.sessions.show', $event) }}#materials">Upload materials @include('partials.icon', ['name' => 'arrow'])</a>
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
        <section class="att-panel sp-next" aria-labelledby="sp-next-title">
            <div class="att-panel-head">
                <h2 id="sp-next-title">Your next speaking engagement</h2>
                @if ($next)<a href="{{ route('speaker.sessions.show', $next) }}">View details @include('partials.icon', ['name' => 'arrow'])</a>@endif
            </div>
            @if ($next)
                @php $p = $next->pivot; @endphp
                <article class="att-feature">
                    <a class="att-feature-media" href="{{ route('speaker.sessions.show', $next) }}" tabindex="-1" aria-hidden="true">
                        @include('partials.event-cover', ['event' => $next, 'variant' => 'card', 'eager' => true])
                    </a>
                    <div class="att-feature-body">
                        <span class="att-chip is-ok">@include('partials.icon', ['name' => 'check'])Confirmed assignment</span>
                        @if ($next->starts_at->isPast())<span class="att-chip is-pending">Happening now</span>@endif
                        <h3><a href="{{ route('speaker.sessions.show', $next) }}">{{ $next->title }}</a></h3>
                        @if ($next->parent)<p class="sp-part-of">Part of {{ $next->parent->title }}</p>@endif
                        <ul class="att-meta">
                            <li>@include('partials.icon', ['name' => 'calendar'])<span>{{ $next->dateRange() }}</span></li>
                            <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $p->placeLabel($next) }}</span></li>
                        </ul>
                        <div class="sp-session-box">
                            <p class="sp-label">@include('partials.icon', ['name' => 'mic'])Your session</p>
                            <p class="sp-session-title">{{ $p->topic ?: 'Topic to be confirmed' }}</p>
                            <p class="sp-session-time">@include('partials.icon', ['name' => 'clock']){{ $p->slotLabel($next) }}</p>
                        </div>
                        @if ($p->instructions)
                            <p class="sp-instructions"><strong>From the organisers:</strong> {{ \Illuminate\Support\Str::limit($p->instructions, 180) }}</p>
                        @endif
                        <div class="att-feature-actions">
                            @if ($p->materials_due_at)
                                <span @class(['att-chip', 'is-pending' => ! $p->materialsDeadlinePassed()])>@include('partials.icon', ['name' => 'file'])Materials due {{ $p->materials_due_at->format('M j, g:i A') }}</span>
                            @endif
                            <span class="att-chip">{{ $nextMaterials->count() }} {{ \Illuminate\Support\Str::plural('file', $nextMaterials->count()) }} submitted</span>
                        </div>
                        <div class="att-feature-actions sp-actions">
                            <a class="btn btn-primary btn-sm" href="{{ route('speaker.sessions.show', $next) }}#materials">@include('partials.icon', ['name' => 'upload'])Prepare materials</a>
                            <a class="btn btn-sm" href="{{ route('events.show', $next) }}">Event page</a>
                            @if ($organisers->isNotEmpty())
                                <a class="btn btn-sm btn-ghost" href="mailto:{{ $organisers->first()->email }}?subject={{ rawurlencode('Speaker session: '.$next->title) }}">@include('partials.icon', ['name' => 'mail'])Contact organiser</a>
                            @endif
                        </div>
                    </div>
                </article>
            @else
                <div class="att-empty">
                    @include('partials.icon', ['name' => 'mic', 'class' => 'icon-lg'])
                    <p>No upcoming speaking engagements.</p>
                    <p class="small">Chapter managers invite you to speak, or you can apply where an event has a call for speakers open.</p>
                    <a class="btn btn-sm" href="{{ route('speaker.events') }}#open-calls">See open calls for speakers</a>
                </div>
            @endif
        </section>

        <section class="att-panel att-updates" aria-labelledby="sp-updates-title">
            <div class="att-panel-head">
                <h2 id="sp-updates-title">Important updates</h2>
                <a href="{{ route('notifications.index') }}">View all @if ($unread)<span class="seg-count">{{ $unread }}</span>@endif</a>
            </div>
            <ul class="signal-list att-timeline" data-att-updates>
                @forelse ($notifications as $item)
                    @include('partials.signal-item', ['item' => $item])
                @empty
                    <li class="signal-empty" data-att-updates-empty>No updates yet. Invitations, schedule changes and material reviews appear here as they happen.</li>
                @endforelse
            </ul>
        </section>
    </div>

    <div class="sp-row">
        <section class="att-panel" aria-labelledby="sp-sessions-title">
            <div class="att-panel-head">
                <h2 id="sp-sessions-title">Your sessions</h2>
                <a href="{{ route('speaker.sessions') }}">View all @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            @if ($later->isEmpty())
                <p class="muted small">{{ $next ? 'No other sessions coming up.' : 'Nothing scheduled.' }}</p>
            @else
                <ul class="att-list sp-plain-list">
                    @foreach ($later as $session)
                        @php $start = $session->pivot->session_starts_at ?? $session->starts_at; @endphp
                        <li>
                            <span class="att-date"><span>{{ $start->format('M') }}</span><strong>{{ $start->format('j') }}</strong></span>
                            <span class="att-list-text">
                                <a href="{{ route('speaker.sessions.show', $session) }}">{{ $session->pivot->topic ?: $session->title }}</a>
                                <span class="muted small">{{ $session->title }}{{ $session->parent ? ' ('.$session->parent->title.')' : '' }} · {{ $session->pivot->session_starts_at ? $start->format('g:i A') : 'time to be confirmed' }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="att-panel" aria-labelledby="sp-materials-title">
            <div class="att-panel-head">
                <h2 id="sp-materials-title">Your materials</h2>
                <a href="{{ route('speaker.materials') }}">View all @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            @if ($recentMaterials->isEmpty())
                <p class="muted small">You have not submitted any files yet.</p>
            @else
                <ul class="att-files">
                    @foreach ($recentMaterials as $material)
                        <li>
                            @include('partials.icon', ['name' => 'file'])
                            <span class="att-list-text">
                                <strong>{{ $material->title }}</strong>
                                <span class="muted small">{{ $material->typeLabel() }} · {{ $material->event->title }}</span>
                            </span>
                            <span class="badge badge-material-{{ $material->status }}">{{ $material->statusLabel() }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="att-panel" aria-labelledby="sp-certs-title">
            <div class="att-panel-head">
                <h2 id="sp-certs-title">My certificates</h2>
                <a href="{{ route('speaker.certificates') }}">View all @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            @if ($certificates->isEmpty())
                <p class="muted small">Your certificate of appreciation is issued after each event you speak at.</p>
            @else
                <ul class="att-files">
                    @foreach ($certificates as $event)
                        <li>
                            @include('partials.icon', ['name' => 'star'])
                            <span class="att-list-text">
                                <strong>Certificate of Appreciation</strong>
                                <span class="muted small">{{ $event->title }}</span>
                            </span>
                            <a class="btn btn-sm" data-download href="{{ route('speaker.certificate', $event) }}" aria-label="Download the certificate for {{ $event->title }}">@include('partials.icon', ['name' => 'download'])PDF</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection
